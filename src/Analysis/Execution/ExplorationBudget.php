<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution;

use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Remaining exploration steps of one function body: statement executions and variable updates.
 */
final class ExplorationBudget
{
    private int $spent = 0;

    /**
     * @param int $steps Step limit, from AnalysisLimitsPolicy::maxSteps().
     */
    public function __construct(private readonly int $steps) {}

    /**
     * Spends one step.
     *
     * @throws UnsupportedException When the limit is exceeded.
     */
    public function spend(): void
    {
        if (++$this->spent > $this->steps) {
            throw new UnsupportedException('Control-flow exploration limit exceeded.');
        }
    }
}
