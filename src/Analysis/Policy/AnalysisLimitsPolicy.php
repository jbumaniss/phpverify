<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Policy;

use PHPVerify\Analysis\Data\ExpressionData;

/**
 * Exploration bounds that keep analysis finite; pass values or override the methods.
 */
class AnalysisLimitsPolicy
{
    /**
     * @param int $steps Maximum statement executions across all paths.
     * @param int $termLength Maximum size in bytes of a compiled expression: its term plus its safety condition.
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
     * Returns the maximum size of a compiled expression: its term plus its safety condition.
     *
     * @return int Size in bytes.
     */
    public function maxTermLength(): int
    {
        return $this->termLength;
    }

    /**
     * Tells whether a compiled expression stays within the size limit.
     *
     * @param ExpressionData $expression Compiled expression or sub-expression.
     * @return bool True when its term and safety condition fit in maxTermLength().
     */
    public function allowsExpression(ExpressionData $expression): bool
    {
        return strlen($expression->term) + strlen($expression->safe) <= $this->maxTermLength();
    }
}
