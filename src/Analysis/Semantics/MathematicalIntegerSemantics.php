<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Semantics;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Contract semantics: arithmetic on unbounded mathematical integers.
 */
final readonly class MathematicalIntegerSemantics implements IntegerSemanticsInterface
{
    /**
     * Keeps only the operand safety; mathematical results never overflow.
     *
     * @param string $term Integer SMT term of the result.
     * @param string $safe Safety condition of the operands.
     * @return ExpressionData Integer expression.
     */
    public function arithmetic(string $term, string $safe): ExpressionData
    {
        return new ExpressionData(SortEnum::Int, $term, $safe);
    }

    /**
     * Accepts every constant; mathematical integers have no range.
     *
     * @param int $value Constant value.
     * @return ExpressionData Safe integer expression.
     */
    public function constant(int $value): ExpressionData
    {
        return new ExpressionData(SortEnum::Int, SmtBuilder::integer($value));
    }

    /**
     * Leaves values unconstrained; mathematical integers have no range.
     *
     * @param SortEnum $sort Sort of the value.
     * @param string $term SMT term of the value.
     * @return string The true literal.
     */
    public function domain(SortEnum $sort, string $term): string
    {
        return SmtBuilder::true();
    }

    /**
     * Mathematical integers do not depend on the host integer width.
     *
     * @return bool Always true.
     */
    public function isSupportedByHost(): bool
    {
        return true;
    }
}
