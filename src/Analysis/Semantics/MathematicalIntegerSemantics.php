<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Semantics;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;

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
}
