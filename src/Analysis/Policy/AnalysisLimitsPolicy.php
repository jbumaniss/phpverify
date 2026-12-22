<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Policy;

/**
 * Exploration bounds that keep analysis finite; pass values or override the methods.
 */
class AnalysisLimitsPolicy
{
    /**
     * @param int $steps Maximum statement executions across all paths.
     * @param int $termLength Maximum length in bytes of an assigned symbolic term.
     */
    public function __construct(
        private readonly int $steps = 2048,
        private readonly int $termLength = 65536,
    ) {}

    /**
     * Returns the maximum number of statement executions across all paths.
     *
     * @return int Positive step budget.
     */
    public function maxSteps(): int
    {
        return $this->steps;
    }

    /**
     * Returns the maximum length of an assigned symbolic term.
     *
     * @return int Length in bytes.
     */
    public function maxTermLength(): int
    {
        return $this->termLength;
    }
}
