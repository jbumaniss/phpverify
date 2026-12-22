<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr\BinaryOp;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;

/**
 * Compiles integer ordering comparisons.
 */
class ComparisonRule extends AbstractIntegerBinaryRule
{
    /**
     * Maps comparison operator nodes to SMT symbols.
     *
     * @return array<class-string<BinaryOp>, string> Node class mapped to SMT operator.
     */
    protected function operators(): array
    {
        return [
            BinaryOp\Smaller::class => '<',
            BinaryOp\SmallerOrEqual::class => '<=',
            BinaryOp\Greater::class => '>',
            BinaryOp\GreaterOrEqual::class => '>=',
        ];
    }

    /**
     * Wraps the comparison as a Boolean result.
     *
     * @param string $term SMT application of the operator.
     * @param string $safe Combined safety condition of the operands.
     * @param ExpressionCompiler $compiler Unused compiler.
     * @return ExpressionData Boolean result.
     */
    protected function result(string $term, string $safe, ExpressionCompiler $compiler): ExpressionData
    {
        return new ExpressionData(SortEnum::Bool, $term, $safe);
    }
}
