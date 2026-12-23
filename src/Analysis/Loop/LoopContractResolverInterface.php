<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Loop;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Exception\UndefinedVariableException;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Supplies the invariants and termination measures of the loops of one function body, and the solver constants of their iterations.
 */
interface LoopContractResolverInterface
{
    /**
     * Compiles the conjunction of the loop's invariants over the given variables.
     *
     * @param Stmt $loop Loop statement.
     * @param array<string, ExpressionData> $variables Variables at the checkpoint.
     * @return ExpressionData Boolean expression with its well-definedness condition; true when the loop declares none.
     * @throws UndefinedVariableException When an invariant reads a variable without a value.
     * @throws UnsupportedException When an invariant is malformed or unsupported.
     */
    public function invariant(Stmt $loop, array $variables): ExpressionData;

    /**
     * Tells whether the loop declares a termination measure.
     *
     * @param Stmt $loop Loop statement.
     * @return bool True when variant() can be compiled.
     * @throws UnsupportedException When the loop's annotations are malformed.
     */
    public function hasVariant(Stmt $loop): bool;

    /**
     * Compiles the loop's termination measure over the given variables.
     *
     * @param Stmt $loop Loop statement declaring a measure.
     * @param array<string, ExpressionData> $variables Variables at the checkpoint.
     * @return ExpressionData Integer expression with its well-definedness condition.
     * @throws UndefinedVariableException When the measure reads a variable without a value.
     * @throws UnsupportedException When the measure is malformed, unsupported or not an integer.
     */
    public function variant(Stmt $loop, array $variables): ExpressionData;

    /**
     * Introduces a fresh solver constant for the value of a variable at the head of an arbitrary iteration.
     *
     * @param string $variable Variable name without the dollar sign.
     * @param TypeInterface $sort Type of the variable.
     * @return string Solver constant name, distinct from every other symbol of the function.
     */
    public function fresh(string $variable, TypeInterface $sort): string;
}
