<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Call\CallResolverInterface;
use PHPVerify\Analysis\Compiler\Builtin\BuiltinFunctionRegistry;
use PHPVerify\Analysis\Compiler\EnumScope;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExecutionResultData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Type\ThrowableClassesInterface;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\Handler\AssignmentHandler;
use PHPVerify\Analysis\Execution\Handler\DoWhileHandler;
use PHPVerify\Analysis\Execution\Handler\ForeachHandler;
use PHPVerify\Analysis\Execution\Handler\ForHandler;
use PHPVerify\Analysis\Execution\Handler\IfHandler;
use PHPVerify\Analysis\Execution\Handler\JumpHandler;
use PHPVerify\Analysis\Execution\Handler\NopHandler;
use PHPVerify\Analysis\Execution\Handler\ReturnHandler;
use PHPVerify\Analysis\Execution\Handler\SwitchHandler;
use PHPVerify\Analysis\Execution\Handler\ThrowHandler;
use PHPVerify\Analysis\Execution\Handler\TryHandler;
use PHPVerify\Analysis\Execution\Handler\UnsetHandler;
use PHPVerify\Analysis\Execution\Handler\WhileHandler;
use PHPVerify\Analysis\Heap\HeapScope;
use PHPVerify\Analysis\Loop\LoopContractResolverInterface;
use PHPVerify\Analysis\Policy\AnalysisLimitsPolicy;
use PHPVerify\Analysis\Policy\FunctionCallPolicy;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Type\UndeclaredVariableTypes;
use PHPVerify\Analysis\Type\VariableTypesInterface;

/**
 * Configured, reusable symbolic executor; creates a fresh ControlFlowExecutor per function body.
 */
class ExecutionEngine
{
    /** @var list<StatementHandlerInterface> */
    private readonly array $handlers;

    private readonly SymbolicSizeBudget $size;

    /**
     * @param ExpressionCompiler $compiler Compiles program expressions and owns the integer semantics and limits.
     * @param list<StatementHandlerInterface>|null $handlers Handlers in priority order; null uses defaultHandlers().
     * @param VariableTypesInterface $variableTypes Source of variable types declared in statement doc comments; by default none are read.
     */
    public function __construct(
        private readonly ExpressionCompiler $compiler = new ExpressionCompiler(),
        ?array $handlers = null,
        private readonly VariableTypesInterface $variableTypes = new UndeclaredVariableTypes(),
    ) {
        $this->handlers = $handlers ?? $this->defaultHandlers();
        $this->size = new SymbolicSizeBudget($this->limits());
    }

    /**
     * Returns the program integer semantics, the single authority for integer bounds and parameter domains.
     *
     * @return IntegerSemanticsInterface Semantics used when compiling program expressions.
     */
    public function integers(): IntegerSemanticsInterface
    {
        return $this->compiler->integers();
    }

    /**
     * Returns the analysis limits of the program compiler, the single authority for steps and expression size.
     *
     * @return AnalysisLimitsPolicy Limits used when exploring and compiling.
     */
    public function limits(): AnalysisLimitsPolicy
    {
        return $this->compiler->limits();
    }

    /**
     * Returns the function call policy of the program compiler, the single authority for call resolution.
     *
     * @return FunctionCallPolicy Policy used when compiling and resolving calls.
     */
    public function functions(): FunctionCallPolicy
    {
        return $this->compiler->functions();
    }

    /**
     * Returns the built-in functions of the program compiler, the single authority for built-in semantics.
     *
     * @return BuiltinFunctionRegistry Built-in functions used when compiling calls.
     */
    public function builtins(): BuiltinFunctionRegistry
    {
        return $this->compiler->builtins();
    }

    /**
     * Compiles a constant expression, such as a default value, with the semantics of the program.
     *
     * @param Expr $expression Constant expression.
     * @return ExpressionData Value and the condition under which PHP computes it.
     * @throws UnsupportedException When the expression is not constant or leaves the supported subset.
     */
    public function constant(Expr $expression): ExpressionData
    {
        if ((new NodeFinder())->findFirstInstanceOf($expression, Expr\CallLike::class) !== null) {
            throw new UnsupportedException('Unsupported call in a constant expression.');
        }
        $relative = (new NodeFinder())->findFirst($expression, static fn (Node $node): bool => $node instanceof Node\Name && $node->isSpecialClassName());
        if ($relative instanceof Node\Name) {
            throw new UnsupportedException("Unsupported relative class name {$relative->toString()} in a constant expression, which callers evaluate too: write the class name.");
        }

        return $this->compiler->compileSideEffectFree($expression, []);
    }

    /**
     * Explores a function body.
     *
     * @param list<Stmt> $statements Function body.
     * @param array<string, ExpressionData> $parameters Initial symbolic value of each parameter.
     * @param TypeInterface $returnSort Required type of returned values.
     * @param CallResolverInterface|null $calls Contracts of callees; null makes calls of functions and static methods unsupported.
     * @param LoopContractResolverInterface|null $loops Loop invariants and measures; null makes loops unsupported.
     * @param HeapData|null $heap Object state at entry; null where no object state is modelled.
     * @param ThrowableClassesInterface|null $throwables Exception classes of the source; null makes catch clauses unsupported.
     * @return ExecutionResultData Returns, uncaught exceptions and obligations of the body.
     * @throws UnsupportedException When the body leaves the supported subset or limits.
     */
    public function analyse(array $statements, array $parameters, TypeInterface $returnSort, ?CallResolverInterface $calls = null, ?LoopContractResolverInterface $loops = null, ?HeapData $heap = null, ?ThrowableClassesInterface $throwables = null): ExecutionResultData
    {
        $this->size->begin();

        return (new ControlFlowExecutor($this->compiler, $this->handlers, $this->limits(), $parameters, $returnSort, $calls, $loops, $heap, $throwables, $this->size))
            ->analyse($statements);
    }

    /**
     * Returns the size budget shared by the exploration of a body and the contracts instantiated for it.
     *
     * @return SymbolicSizeBudget Budget of the function being verified.
     */
    public function size(): SymbolicSizeBudget
    {
        return $this->size;
    }

    /**
     * Returns the heap services of the program compiler, shared with the default contract compiler.
     *
     * @return HeapScope Heap services of the current analysis.
     */
    public function heaps(): HeapScope
    {
        return $this->compiler->heaps();
    }

    /**
     * Returns the enums of the program compiler, shared with the default contract compiler.
     *
     * @return EnumScope Enums of the current analysis.
     */
    public function enums(): EnumScope
    {
        return $this->compiler->enums();
    }

    /**
     * Lists the built-in statement handlers; override to add or replace handlers.
     *
     * @return list<StatementHandlerInterface> Handlers in priority order.
     */
    protected function defaultHandlers(): array
    {
        return [
            new NopHandler(),
            new ReturnHandler(),
            new ThrowHandler(),
            new AssignmentHandler($this->variableTypes),
            new UnsetHandler($this->compiler->variables()),
            new IfHandler(),
            new SwitchHandler(),
            new TryHandler($this->compiler->variables()),
            new WhileHandler(),
            new ForHandler(),
            new DoWhileHandler(),
            new ForeachHandler($this->compiler->variables()),
            new JumpHandler(),
        ];
    }
}
