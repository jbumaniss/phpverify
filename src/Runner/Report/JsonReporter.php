<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Report;

use PHPVerify\Project\Data\FileResultData;
use PHPVerify\Runner\Data\ProblemData;
use PHPVerify\Runner\Data\ReportData;
use PHPVerify\Runner\Output\ReportOutputInterface;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Writes the whole report, problems included, as one JSON document for tools.
 */
final readonly class JsonReporter implements ReporterInterface
{
    /** Version of the document structure; raised when a field is removed or changes meaning. */
    public const int VERSION = 1;

    /** @inheritDoc */
    public function report(ReportData $report, ReportOutputInterface $output): void
    {
        $output->write(json_encode([
            'version' => self::VERSION,
            'status' => $report->status()->value,
            'exitCode' => $report->status()->exitCode(),
            'summary' => [
                'files' => count($report->files),
                'declarations' => count($report->results()),
                'verified' => $report->count(VerificationStatus::Verified),
                'disproved' => $report->count(VerificationStatus::Disproved),
                'unknown' => $report->count(VerificationStatus::Unknown),
            ],
            'results' => array_merge(...array_map($this->results(...), $report->files)),
            'problems' => array_map(static fn (ProblemData $problem): array => ['file' => $problem->path, 'message' => $problem->message], $report->problems),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * Describes the results of one file.
     *
     * @param FileResultData $file Analysed file.
     * @return list<array<string, string|int|null>> One entry per declaration.
     */
    private function results(FileResultData $file): array
    {
        return array_map(static fn (VerificationResult $result): array => [
            'file' => $file->path,
            'line' => $result->line,
            'declaration' => $result->declaration(),
            'class' => $result->class,
            'name' => $result->name,
            'status' => $result->status->value,
            'message' => $result->message,
            'causeLine' => $result->causeLine,
            'counterexample' => $result->counterexample,
        ], $file->results);
    }
}
