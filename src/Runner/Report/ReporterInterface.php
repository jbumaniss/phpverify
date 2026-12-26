<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Report;

use PHPVerify\Runner\Data\ReportData;
use PHPVerify\Runner\Output\ReportOutputInterface;

/**
 * Presents the outcome of a run.
 */
interface ReporterInterface
{
    /**
     * Writes the report.
     *
     * @param ReportData $report Outcome of the run.
     * @param ReportOutputInterface $output Receives the text.
     */
    public function report(ReportData $report, ReportOutputInterface $output): void;
}
