<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\ReturnPointData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\SortEnum;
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
     * @return list<SymbolicStateData> States leaving the last statement without returning.
     */
    public function walk(array $statements, array $states): array;

    /**
     * Compiles an expression in a state, recording a read of an undefined variable.
     *
     * @param Expr $expression Expression to compile.
     * @param SymbolicStateData $state State providing variables and the path condition.
     * @return ExpressionData|null Compiled expression, or null when the path reads an undefined variable.
     */
    public function evaluate(Expr $expression, SymbolicStateData $state): ?ExpressionData;

    /**
     * Returns the obligations collected for this body.
     *
     * @return ProofObligationCollector Shared obligation collector.
     */
    public function obligations(): ProofObligationCollector;

    /**
     * Records a reachable return.
     *
     * @param ReturnPointData $return Return path and value.
     */
    public function addReturn(ReturnPointData $return): void;

    /**
     * Returns the declared return sort of the function.
     *
     * @return SortEnum Required sort of returned values.
     */
    public function returnSort(): SortEnum;

    /**
     * Returns the exploration limits in force.
     *
     * @return AnalysisLimitsPolicy Limits for this body.
     */
    public function limits(): AnalysisLimitsPolicy;
}
