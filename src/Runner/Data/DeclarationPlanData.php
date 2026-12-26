<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Data;

use PHPVerify\Generation\Data\SkippedInputData;
use PHPVerify\Generation\Data\TestPlanData;

/**
 * Test plan of one declaration with the file declaring it.
 */
final readonly class DeclarationPlanData
{
    /**
     * @param string $path Source file relative to the working directory, or absolute.
     * @param TestPlanData $plan Test plan.
     */
    public function __construct(public string $path, public TestPlanData $plan) {}

    /**
     * Counts the inputs without a test by reason.
     *
     * @return array<string, int> Number of inputs by reason, in order of appearance.
     */
    public function skipped(): array
    {
        return array_count_values(array_map(static fn (SkippedInputData $input): string => $input->reason, $this->plan->skipped));
    }
}
