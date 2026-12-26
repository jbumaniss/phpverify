<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Report;

use PHPVerify\Runner\Data\DeclarationPlanData;
use PHPVerify\Runner\Data\GenerationReportData;
use PHPVerify\Runner\Output\ReportOutputInterface;

/**
 * Lists each declaration with its number of tests and everything left out, then each test file.
 */
final readonly class TextGenerationReporter implements GenerationReporterInterface
{
    /** @inheritDoc */
    public function report(GenerationReportData $report, ReportOutputInterface $output): void
    {
        foreach ($report->declarations as $declaration) {
            $output->write($this->declaration($declaration));
        }
        foreach ($report->files as $file) {
            $output->write("{$file->path} [{$file->state->value}] {$file->state->explanation()}\n");
        }
        foreach ($report->problems as $problem) {
            $output->writeError(($problem->path === null ? '' : "{$problem->path}: ") . "{$problem->message}\n");
        }
    }

    /**
     * Describes one declaration.
     *
     * @param DeclarationPlanData $declaration Plan.
     * @return string Lines of the report.
     */
    private function declaration(DeclarationPlanData $declaration): string
    {
        $plan = $declaration->plan;
        $lines = ["{$declaration->path}:{$plan->declaration->result->line} {$plan->declaration->result->declaration()} [tests: " . count($plan->cases) . ']'];
        foreach ($declaration->skipped() as $reason => $count) {
            $lines[] = "  Skipped inputs: {$count}, because {$reason}.";
        }

        return implode("\n", [...$lines, ...array_map(static fn (string $note): string => '  ' . rtrim($note), $plan->notes)]) . "\n";
    }
}
