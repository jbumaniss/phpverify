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
     * @param bool $check Whether the files were only checked, which must confirm that they are current.
     */
    public function __construct(public array $declarations, public array $files, public array $problems = [], public bool $check = false) {}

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
     * @return int 0 when every test file is as generated, 1 when some are not or a check could not confirm it, 2 when the generation was incomplete.
     */
    public function exitCode(): int
    {
        return match (true) {
            $this->problems !== [] => 2,
            array_filter($this->files, fn (TestFileReportData $file): bool => $this->check ? !$file->state->isConfirmed() : !$file->state->isSettled()) !== [] => 1,
            default => 0,
        };
    }
}
