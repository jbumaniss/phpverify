<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Policy;

use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Machine integer range modelled for PHP int values; override to model another width.
 */
class IntegerModelPolicy
{
    /**
     * Returns the smallest representable integer as an SMT term.
     *
     * @return string SMT numeral term.
     */
    public function minimum(): string
    {
        return '(- 9223372036854775808)';
    }

    /**
     * Returns the largest representable integer as an SMT term.
     *
     * @return string SMT numeral term.
     */
    public function maximum(): string
    {
        return '9223372036854775807';
    }

    /**
     * Tells whether the running PHP build uses this integer model.
     *
     * @return bool True when the host integer width matches.
     */
    public function isSupportedByHost(): bool
    {
        return PHP_INT_SIZE === 8;
    }

    /**
     * Builds the condition that a term lies in the representable range.
     *
     * @param string $term Integer SMT term.
     * @return string Boolean SMT term.
     */
    public function range(string $term): string
    {
        return SmtBuilder::and(SmtBuilder::apply('<=', $this->minimum(), $term), SmtBuilder::apply('<=', $term, $this->maximum()));
    }

    /**
     * Builds the domain constraint for a typed value of the given sort.
     *
     * @param SortEnum $sort Value sort.
     * @param string $term SMT term of the value.
     * @return string Boolean SMT term; true when the sort is unconstrained.
     */
    public function domain(SortEnum $sort, string $term): string
    {
        return $sort === SortEnum::Int ? $this->range($term) : SmtBuilder::true();
    }
}
