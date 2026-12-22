<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr\BinaryOp;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;

/**
 * Compiles integer addition, subtraction and multiplication.
 */
class ArithmeticRule extends AbstractIntegerBinaryRule
{
    /**
     * Maps arithmetic operator nodes to SMT symbols.
     *
     * @return array<class-string<BinaryOp>, string> Node class mapped to SMT operator.
     */
    protected function operators(): array
    {
        return [BinaryOp\Plus::class => '+', BinaryOp\Minus::class => '-', BinaryOp\Mul::class => '*'];
    }

    /**
     * Applies the compiler's arithmetic semantics to the result.
     *
     * @param string $term SMT application of the operator.
     * @param string $safe Combined safety condition of the operands.
     * @param ExpressionCompiler $compiler Compiler providing integer semantics.
     * @return ExpressionData Integer result.
     */
    protected function result(string $term, string $safe, ExpressionCompiler $compiler): ExpressionData
    {
        return $compiler->integers()->arithmetic($term, $safe);
    }
}
