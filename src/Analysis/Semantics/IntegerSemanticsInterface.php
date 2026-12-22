<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Semantics;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;

/**
 * Defines the integer model: which arithmetic results are safe and which typed values can occur.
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

    /**
     * Compiles an integer constant with the condition that it is representable.
     *
     * @param int $value Constant value.
     * @return ExpressionData Integer expression; unsafe when the value lies outside the model.
     */
    public function constant(int $value): ExpressionData;

    /**
     * Builds the constraint every value of a declared type satisfies, such as a parameter.
     *
     * @param SortEnum $sort Sort of the value.
     * @param string $term SMT term of the value.
     * @return string Boolean SMT term; true when the sort is unconstrained.
     */
    public function domain(SortEnum $sort, string $term): string;

    /**
     * Tells whether the running PHP build matches these semantics.
     *
     * @return bool True when results of the analysis apply to this host.
     */
    public function isSupportedByHost(): bool;
}
