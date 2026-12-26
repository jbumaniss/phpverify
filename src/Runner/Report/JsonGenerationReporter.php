<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Report;

use PHPVerify\Generation\Data\SkippedInputData;
use PHPVerify\Runner\Data\DeclarationPlanData;
use PHPVerify\Runner\Data\GenerationReportData;
use PHPVerify\Runner\Data\ProblemData;
use PHPVerify\Runner\Data\TestFileReportData;
use PHPVerify\Runner\Output\ReportOutputInterface;

/**
 * Writes one JSON object; its version changes when existing keys change their meaning.
 */
final readonly class JsonGenerationReporter implements GenerationReporterInterface
{
    /** Version of the document. */
    public const int VERSION = 1;

    /** @inheritDoc */
    public function report(GenerationReportData $report, ReportOutputInterface $output): void
    {
        $output->write(json_encode([
            'version' => self::VERSION,
            'exitCode' => $report->exitCode(),
            'summary' => ['declarations' => count($report->declarations), 'tests' => $report->tests(), 'files' => count($report->files)],
            'declarations' => array_map(static fn (DeclarationPlanData $declaration): array => [
                'file' => $declaration->path,
                'line' => $declaration->plan->declaration->result->line,
                'declaration' => $declaration->plan->declaration->result->declaration(),
                'status' => $declaration->plan->declaration->result->status->value,
                'tests' => count($declaration->plan->cases),
                'skipped' => array_map(static fn (SkippedInputData $input): array => ['input' => $input->input->describe(), 'reason' => $input->reason], $declaration->plan->skipped),
                'notes' => $declaration->plan->notes,
                'decided' => $declaration->plan->decided,
            ], $report->declarations),
            'files' => array_map(static fn (TestFileReportData $file): array => ['file' => $file->path, 'state' => $file->state->value, 'tests' => $file->tests], $report->files),
            'problems' => array_map(static fn (ProblemData $problem): array => ['file' => $problem->path, 'message' => $problem->message], $report->problems),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n");
    }
}
