<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution;

use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Policy\AnalysisLimitsPolicy;

/**
 * Remaining size of the symbolic text one function may accumulate: path conditions, obligations, values, object state
 * and instantiated contracts.
 *
 * Callers reserve the size of the operands before building a term from them, so that the limit applies before the
 * memory is allocated. Reservations are never returned, since terms are kept until the solver has seen them.
 */
final class SymbolicSizeBudget
{
    private int $reserved = 0;

    /**
     * @param AnalysisLimitsPolicy $limits Policy whose maxAccumulatedLength() bounds the reservations.
     */
    public function __construct(private readonly AnalysisLimitsPolicy $limits = new AnalysisLimitsPolicy()) {}

    /**
     * Starts the analysis of another function with the whole budget.
     */
    public function begin(): void
    {
        $this->reserved = 0;
    }

    /**
     * Reserves the size of the terms.
     *
     * @param string ...$terms SMT terms about to be kept or copied into a larger term; repeat a term for each copy.
     * @throws UnsupportedException When the limit is exceeded.
     */
    public function reserve(string ...$terms): void
    {
        $this->reserved += array_sum(array_map(strlen(...), $terms));
        if ($this->reserved > $this->limits->maxAccumulatedLength()) {
            throw new UnsupportedException('Accumulated symbolic size limit exceeded.');
        }
    }
}
