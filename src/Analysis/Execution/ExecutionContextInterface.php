<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\EvaluationData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Type\ThrowableClassesInterface;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\Completion\CompletionStack;
use PHPVerify\Analysis\Execution\Loop\LoopContext;
use PHPVerify\Analysis\Heap\HeapScope;
use PHPVerify\Analysis\Policy\AnalysisLimitsPolicy;

/**
 * Services a statement handler may use while executing one function body.
 */
interface ExecutionContextInterface
{
    /**
     * Executes nested statements on the given states.
     *
     * @param list<Stmt> $statements Statements to execute.
     * @param list<SymbolicStateData> $states States entering the first statement.
     * @return list<SymbolicStateData> States leaving the last statement that complete normally.
     */
    public function walk(array $statements, array $states): array;

    /**
     * Compiles an expression without side effects in a state, recording a read of an undefined variable.
     *
     * @param Expr $expression Expression to compile.
     * @param SymbolicStateData $state State providing variables and the path condition.
     * @return ExpressionData|null Compiled expression, or null when the path reads an undefined variable.
     * @throws UnsupportedException When the expression contains an assignment, increment or decrement anywhere, even in an operand its rule does not compile, or exceeds an analysis limit.
     */
    public function evaluate(Expr $expression, SymbolicStateData $state): ?ExpressionData;

    /**
     * Evaluates an expression in PHP evaluation order, on every path PHP may take through it.
     *
     * The expression may assign, increment or decrement variables, call and throw, in operands whose rules declare how
     * they are evaluated: always (EvaluationOrderInterface) or conditionally (ConditionalEvaluationInterface). Safety of
     * each effect is recorded as an obligation and assumed on the paths that follow it. A path that throws completes
     * through completions(). A handler must continue every returned evaluation.
     *
     * @param Expr $expression Expression to evaluate.
     * @param SymbolicStateData $state State before evaluation.
     * @return list<EvaluationData> State and value of each path that completes; empty when each throws or reads an undefined variable.
     * @throws UnsupportedException For an unsupported or order-dependent effect, or when an analysis limit is exceeded.
     */
    public function evaluations(Expr $expression, SymbolicStateData $state): array;

    /**
     * Evaluates an expression as evaluations() does, for callers that continue on one path only.
     *
     * @param Expr $expression Expression to evaluate.
     * @param SymbolicStateData $state State before evaluation.
     * @return EvaluationData|null State after the effects and the expression's value, or null when no path completes.
     * @throws UnsupportedException When evaluations() does, or when several paths complete.
     */
    public function evaluateWithEffects(Expr $expression, SymbolicStateData $state): ?EvaluationData;

    /**
     * Lists the variables that executing statements or evaluating expressions may change, as declared by the registered handlers and found by the side-effect evaluator.
     *
     * @param list<Node> $nodes Statements and expressions.
     * @return list<string> Variable names without the dollar sign.
     * @throws UnsupportedException When a statement has no handler, its handler declares no variable effects (VariableEffectsInterface), or an expression exceeds an analysis limit.
     */
    public function modifiedBy(array $nodes): array;

    /**
     * Returns the obligations collected for this body.
     *
     * @return ProofObligationCollector Shared obligation collector.
     */
    public function obligations(): ProofObligationCollector;

    /**
     * Returns the enclosing constructs that receive returns, breaks and continues.
     *
     * A handler ending a path sends its completion here, so that every enclosing construct sees it.
     *
     * @return CompletionStack Shared completion stack.
     */
    public function completions(): CompletionStack;

    /**
     * Returns the exception classes of the analysed source, the single authority for what a catch clause matches.
     *
     * @return ThrowableClassesInterface Exception classes.
     * @throws UnsupportedException When the analysis was given none.
     */
    public function throwables(): ThrowableClassesInterface;

    /**
     * Returns the declared return sort of the function.
     *
     * @return TypeInterface Required type of returned values.
     */
    public function returnSort(): TypeInterface;

    /**
     * Returns the loop services of this body: loop contracts and the enclosing loops receiving break and continue.
     *
     * @return LoopContext Shared loop context.
     */
    public function loops(): LoopContext;

    /**
     * Returns the exploration limits in force.
     *
     * @return AnalysisLimitsPolicy Limits for this body.
     */
    public function limits(): AnalysisLimitsPolicy;

    /**
     * Returns the size budget of this body. A handler continuing a state on several branches reserves the path and
     * condition of each further branch before building it.
     *
     * @return SymbolicSizeBudget Budget shared by everything the function accumulates.
     */
    public function size(): SymbolicSizeBudget;

    /**
     * Returns the heap services of this body, through which annotations compiled outside the program compiler read object state.
     *
     * @return HeapScope Shared heap services.
     */
    public function heaps(): HeapScope;
}
