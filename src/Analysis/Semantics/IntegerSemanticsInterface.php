<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Semantics;

use PHPVerify\Analysis\Data\ExpressionData;

/**
 * Defines when an integer arithmetic result is safe to use.
 */
interface IntegerSemanticsInterface
{
    /**
     * Wraps an arithmetic term with the safety condition of these semantics.
     *
     * @param string $term Integer SMT term of the result.
     * @param string $safe Safety condition of the operands.
     * @return ExpressionData Integer expression with its combined safety condition.
     */
    public function arithmetic(string $term, string $safe): ExpressionData;
}
