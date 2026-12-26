<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Data;

/**
 * Everything one test generation has to report.
 */
final readonly class GenerationReportData
{
    /**
     * @param list<DeclarationPlanData> $declarations Plans in source order.
     * @param list<TestFileReportData> $files Test files.
     * @param list<ProblemData> $problems What made the generation incomplete.
     */
    public function __construct(public array $declarations, public array $files, public array $problems = []) {}

    /**
     * Counts the tests the sources give.
     *
     * @return int Number of tests.
     */
    public function tests(): int
    {
        return array_sum(array_map(static fn (DeclarationPlanData $declaration): int => count($declaration->plan->cases), $this->declarations));
    }

    /**
     * Returns the process exit code.
     *
     * @return int 0 when every test file is as generated, 1 when some are not, 2 when the generation was incomplete.
     */
    public function exitCode(): int
    {
        return match (true) {
            $this->problems !== [] => 2,
            array_filter($this->files, static fn (TestFileReportData $file): bool => !$file->state->isSettled()) !== [] => 1,
            default => 0,
        };
    }
}
