<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Call\CallResolverInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\CompletionData;
use PHPVerify\Analysis\Data\EvaluationData;
use PHPVerify\Analysis\Data\ExecutionResultData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Type\ThrowableClassesInterface;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Type\VoidType;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\Completion\CompletionStack;
use PHPVerify\Analysis\Execution\Completion\FunctionFrame;
use PHPVerify\Analysis\Execution\Loop\LoopContext;
use PHPVerify\Analysis\Heap\HeapScope;
use PHPVerify\Analysis\Loop\LoopContractResolverInterface;
use PHPVerify\Analysis\Policy\AnalysisLimitsPolicy;

/**
 * Explores one function body path by path, dispatching statements to handlers; single use per body.
 */
final class ControlFlowExecutor implements ExecutionContextInterface
{
    private readonly FunctionFrame $function;

    private readonly CompletionStack $completions;

    private ProofObligationCollector $obligations;

    private ExplorationBudget $budget;

    private SideEffectEvaluator $effects;

    private LoopContext $loops;

    /** @var array<int, list<string>> */
    private array $modifications = [];

    /**
     * @param ExpressionCompiler $compiler Compiles program expressions.
     * @param list<StatementHandlerInterface> $handlers Statement handlers in priority order.
     * @param AnalysisLimitsPolicy $limits Exploration limits.
     * @param array<string, ExpressionData> $parameters Initial symbolic value of each parameter.
     * @param TypeInterface $returnSort Required type of returned values.
     * @param CallResolverInterface|null $calls Contracts of callees; null makes calls that need one unsupported.
     * @param LoopContractResolverInterface|null $loops Loop invariants and measures; null makes loops unsupported.
     * @param HeapData|null $heap Object state at entry; null where no object state is modelled.
     * @param ThrowableClassesInterface|null $throwables Exception classes of the source; null makes catch clauses unsupported.
     * @param SymbolicSizeBudget $size Budget charged for what exploration accumulates.
     */
    public function __construct(
        private readonly ExpressionCompiler $compiler,
        private readonly array $handlers,
        private readonly AnalysisLimitsPolicy $limits,
        private readonly array $parameters,
        private readonly TypeInterface $returnSort,
        ?CallResolverInterface $calls = null,
        ?LoopContractResolverInterface $loops = null,
        private readonly ?HeapData $heap = null,
        private readonly ?ThrowableClassesInterface $throwables = null,
        private readonly SymbolicSizeBudget $size = new SymbolicSizeBudget(),
    ) {
        $this->function = new FunctionFrame();
        $this->completions = new CompletionStack($this->function, $size);
        $this->obligations = new ProofObligationCollector($size);
        $this->budget = new ExplorationBudget($limits->maxSteps());
        $this->effects = new SideEffectEvaluator($compiler, $this->budget, $this->completions, $calls, $size);
        $this->loops = new LoopContext($compiler->integers(), $loops, $this->completions);
    }

    /**
     * Explores every path of the body and collects returns and obligations.
     *
     * @param list<Stmt> $statements Function body.
     * @return ExecutionResultData Returns, uncaught exceptions and obligations of the body.
     * @throws UnsupportedException When the body leaves the supported subset or limits.
     */
    public function analyse(array $statements): ExecutionResultData
    {
        foreach ($this->walk($statements, [SymbolicStateData::entry($this->parameters, $this->heap)]) as $state) {
            $this->end($state);
        }

        return new ExecutionResultData($this->function->returns(), $this->obligations, $this->function->throws());
    }

    /**
     * Ends a path that reaches the end of the body: a void function returns there, any other must not reach it.
     *
     * @param SymbolicStateData $state State after the last statement.
     */
    private function end(SymbolicStateData $state): void
    {
        if ($this->returnSort instanceof VoidType) {
            $this->completions->complete(CompletionData::return($state, VoidType::value()));
        } else {
            $this->obligations->add(ObligationEnum::ReturnCoverage, $state->path);
        }
    }

    /** @inheritDoc */
    public function walk(array $statements, array $states): array
    {
        foreach ($statements as $statement) {
            $states = $this->executeAll($statement, $states);
        }

        return $states;
    }

    /** @inheritDoc */
    public function evaluate(Expr $expression, SymbolicStateData $state): ?ExpressionData
    {
        return $this->effects->evaluateWithoutEffects($expression, $state, $this->obligations);
    }

    /** @inheritDoc */
    public function evaluateWithEffects(Expr $expression, SymbolicStateData $state): ?EvaluationData
    {
        $evaluations = $this->evaluations($expression, $state);

        return count($evaluations) <= 1
            ? $evaluations[0] ?? null
            : throw new UnsupportedException("Unsupported {$expression->getType()} here: its evaluation continues on several paths.");
    }

    /** @inheritDoc */
    public function evaluations(Expr $expression, SymbolicStateData $state): array
    {
        return $this->effects->evaluations($expression, $state, $this->obligations);
    }

    /** @inheritDoc */
    public function modifiedBy(array $nodes): array
    {
        $names = [];
        foreach ($nodes as $node) {
            $names = [...$names, ...($this->modifications[spl_object_id($node)] ??= $this->modifiedByNode($node))];
        }

        return array_values(array_unique($names));
    }

    /** @inheritDoc */
    public function obligations(): ProofObligationCollector
    {
        return $this->obligations;
    }

    /** @inheritDoc */
    public function completions(): CompletionStack
    {
        return $this->completions;
    }

    /** @inheritDoc */
    public function throwables(): ThrowableClassesInterface
    {
        return $this->throwables ?? throw new UnsupportedException('Unsupported catch: no exception classes are available.');
    }

    /** @inheritDoc */
    public function returnSort(): TypeInterface
    {
        return $this->returnSort;
    }

    /** @inheritDoc */
    public function loops(): LoopContext
    {
        return $this->loops;
    }

    /** @inheritDoc */
    public function limits(): AnalysisLimitsPolicy
    {
        return $this->limits;
    }

    /** @inheritDoc */
    public function size(): SymbolicSizeBudget
    {
        return $this->size;
    }

    /** @inheritDoc */
    public function heaps(): HeapScope
    {
        return $this->compiler->heaps();
    }

    /**
     * Executes one statement on every live state.
     *
     * @param Stmt $statement Statement to execute.
     * @param list<SymbolicStateData> $states States before the statement.
     * @return list<SymbolicStateData> States after the statement.
     */
    private function executeAll(Stmt $statement, array $states): array
    {
        $next = [];
        foreach ($states as $state) {
            $this->budget->spend();
            try {
                $after = $this->handlerFor($statement)->execute($statement, $state, $this);
            } catch (UnsupportedException $exception) {
                throw $exception->locate($statement->getStartLine());
            }
            $this->size->reserve(...array_map(static fn (SymbolicStateData $branch): string => $branch->path, array_slice($after, 1)));
            $next = [...$next, ...$after];
        }

        return $next;
    }

    /**
     * Lists the variables one statement or expression may change, asking the statement's handler or the side-effect evaluator.
     *
     * @param Node $node Statement or expression.
     * @return list<string> Variable names without the dollar sign.
     * @throws UnsupportedException When the statement's handler declares no variable effects, or for another kind of node.
     */
    private function modifiedByNode(Node $node): array
    {
        return match (true) {
            $node instanceof Expr => $this->effects->modifiedVariables($node),
            $node instanceof Stmt => $this->effectsOf($this->handlerFor($node), $node)->modifiedVariables($node, $this),
            default => throw new UnsupportedException('Unsupported node in a loop: ' . $node->getType()),
        };
    }

    /**
     * Returns a handler's declaration of its variable effects.
     *
     * @param StatementHandlerInterface $handler Handler executing the statement.
     * @param Stmt $statement Statement it executes.
     * @return VariableEffectsInterface The same handler.
     * @throws UnsupportedException When the handler declares no variable effects.
     */
    private function effectsOf(StatementHandlerInterface $handler, Stmt $statement): VariableEffectsInterface
    {
        return $handler instanceof VariableEffectsInterface
            ? $handler
            : throw new UnsupportedException("Unsupported loop: the handler of {$statement->getType()} does not declare which variables it changes.");
    }

    /**
     * Finds the first handler supporting the statement.
     *
     * @param Stmt $statement PHP statement node.
     * @return StatementHandlerInterface Matching handler.
     * @throws UnsupportedException When no handler matches.
     */
    private function handlerFor(Stmt $statement): StatementHandlerInterface
    {
        foreach ($this->handlers as $handler) {
            if ($handler->supports($statement)) {
                return $handler;
            }
        }

        throw $this->unsupported($statement);
    }

    /**
     * Describes a statement no handler supports, naming the expression of an expression statement.
     *
     * @param Stmt $statement Unsupported statement.
     * @return UnsupportedException Exception to throw.
     */
    private function unsupported(Stmt $statement): UnsupportedException
    {
        return new UnsupportedException($statement instanceof Stmt\Expression
            ? 'Unsupported expression statement: ' . $statement->expr->getType()
            : 'Unsupported statement: ' . $statement->getType());
    }
}
