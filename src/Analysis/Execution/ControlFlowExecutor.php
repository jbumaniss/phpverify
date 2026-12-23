<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Call\CallResolverInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\EvaluationData;
use PHPVerify\Analysis\Data\ExecutionResultData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\ReturnPointData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\Loop\LoopContext;
use PHPVerify\Analysis\Loop\LoopContractResolverInterface;
use PHPVerify\Analysis\Policy\AnalysisLimitsPolicy;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Explores one function body path by path, dispatching statements to handlers; single use per body.
 */
final class ControlFlowExecutor implements ExecutionContextInterface
{
    /** @var list<ReturnPointData> */
    private array $returns = [];

    private ProofObligationCollector $obligations;

    private ExplorationBudget $budget;

    private SideEffectEvaluator $effects;

    private LoopContext $loops;

    /**
     * @param ExpressionCompiler $compiler Compiles program expressions.
     * @param list<StatementHandlerInterface> $handlers Statement handlers in priority order.
     * @param AnalysisLimitsPolicy $limits Exploration limits.
     * @param array<string, ExpressionData> $parameters Initial symbolic value of each parameter.
     * @param SortEnum $returnSort Required sort of returned values.
     * @param CallResolverInterface|null $calls Contracts of callees; null makes calls that need one unsupported.
     * @param LoopContractResolverInterface|null $loops Loop invariants and measures; null makes loops unsupported.
     */
    public function __construct(
        private readonly ExpressionCompiler $compiler,
        private readonly array $handlers,
        private readonly AnalysisLimitsPolicy $limits,
        private readonly array $parameters,
        private readonly SortEnum $returnSort,
        ?CallResolverInterface $calls = null,
        ?LoopContractResolverInterface $loops = null,
    ) {
        $this->obligations = new ProofObligationCollector();
        $this->budget = new ExplorationBudget($limits->maxSteps());
        $this->effects = new SideEffectEvaluator($compiler, $this->budget, $calls);
        $this->loops = new LoopContext($compiler->integers(), $loops);
    }

    /**
     * Explores every path of the body and collects returns and obligations.
     *
     * @param list<Stmt> $statements Function body.
     * @return ExecutionResultData Returns and obligations of the body.
     * @throws UnsupportedException When the body leaves the supported subset or limits.
     */
    public function analyse(array $statements): ExecutionResultData
    {
        foreach ($this->walk($statements, [new SymbolicStateData(SmtBuilder::true(), $this->parameters)]) as $state) {
            $this->obligations->add(ObligationEnum::ReturnCoverage, $state->path);
        }

        return new ExecutionResultData($this->returns, $this->obligations);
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
        return $this->effects->evaluate($expression, $state, $this->obligations);
    }

    /** @inheritDoc */
    public function obligations(): ProofObligationCollector
    {
        return $this->obligations;
    }

    /** @inheritDoc */
    public function addReturn(ReturnPointData $return): void
    {
        $this->returns[] = $return;
    }

    /** @inheritDoc */
    public function returnSort(): SortEnum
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
            $next = [...$next, ...$this->handlerFor($statement)->execute($statement, $state, $this)];
        }

        return $next;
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
