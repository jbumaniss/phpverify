<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Report;

use PHPVerify\Runner\Data\ReportData;
use PHPVerify\Runner\Output\ReportOutputInterface;
use PHPVerify\VerificationResult;

/**
 * Writes one line per declaration for people, and problems to the error output.
 */
final readonly class TextReporter implements ReporterInterface
{
    /** @inheritDoc */
    public function report(ReportData $report, ReportOutputInterface $output): void
    {
        foreach ($report->files as $file) {
            foreach ($file->results as $result) {
                $output->write($this->line($file->path, $result));
            }
        }

        foreach ($report->problems as $problem) {
            $output->writeError(($problem->path === null ? '' : "{$problem->path}: ") . "{$problem->message}\n");
        }
    }

    /**
     * Formats one result, naming the line of an unsupported construct inside the declaration.
     *
     * @param string $path File declaring it.
     * @param VerificationResult $result Result to format.
     * @return string One line, and an indented one for a counterexample.
     */
    private function line(string $path, VerificationResult $result): string
    {
        $cause = $result->causeLine === null || $result->causeLine === $result->line ? '' : " (line {$result->causeLine})";
        $counterexample = $result->counterexample === null ? '' : "  {$result->counterexample}\n";

        return "{$path}:{$result->line} {$result->declaration()} [{$result->status->value}] {$result->message}{$cause}\n{$counterexample}";
    }
}
