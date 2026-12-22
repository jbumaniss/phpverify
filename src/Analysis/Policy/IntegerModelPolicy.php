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
     * Tells whether a constant lies in the representable range.
     *
     * @param int $value Constant value.
     * @return bool True when minimum() <= $value <= maximum().
     */
    public function contains(int $value): bool
    {
        return self::compare($this->minimum(), $value) <= 0 && self::compare($this->maximum(), $value) >= 0;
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

    /**
     * Compares an SMT numeral bound with a constant; a bound beyond the host range lies beyond every constant.
     *
     * @param string $numeral SMT numeral such as 127 or (- 128).
     * @param int $value Constant value.
     * @return int Negative, zero or positive as the bound is below, equal to or above the value.
     * @throws \LogicException When the bound is not an SMT numeral.
     */
    private static function compare(string $numeral, int $value): int
    {
        if (preg_match('/^(?:\(- (\d+)\)|(\d+))$/', $numeral, $match) !== 1) {
            throw new \LogicException("Integer bound is not an SMT numeral: {$numeral}");
        }

        $decimal = $match[1] !== '' ? '-' . $match[1] : $match[2];
        $bound = filter_var($decimal, FILTER_VALIDATE_INT);

        return $bound === false ? ($decimal[0] === '-' ? -1 : 1) : $bound <=> $value;
    }
}
