<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Data;

use PHPVerify\Project\Data\FileResultData;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Outcome of one run, independent of how it is reported.
 */
final readonly class ReportData
{
    /**
     * @param list<FileResultData> $files Results per analysed file.
     * @param list<ProblemData> $problems What could not be analysed.
     */
    public function __construct(public array $files, public array $problems = []) {}

    /**
     * Lists the results of all files.
     *
     * @return list<VerificationResult> Results in file and source order.
     */
    public function results(): array
    {
        return array_merge(...array_map(static fn (FileResultData $file): array => $file->results, $this->files));
    }

    /**
     * Counts the declarations with the given outcome.
     *
     * @param VerificationStatus $status Outcome to count.
     * @return int Number of declarations.
     */
    public function count(VerificationStatus $status): int
    {
        return count(array_filter($this->results(), static fn (VerificationResult $result): bool => $result->status === $status));
    }

    /**
     * Returns the outcome of the run: the one with the highest exit code, where every problem counts as unknown.
     *
     * @return VerificationStatus Outcome of the run.
     */
    public function status(): VerificationStatus
    {
        return match (true) {
            $this->problems !== [], $this->count(VerificationStatus::Unknown) > 0 => VerificationStatus::Unknown,
            $this->count(VerificationStatus::Disproved) > 0 => VerificationStatus::Disproved,
            default => VerificationStatus::Verified,
        };
    }
}
