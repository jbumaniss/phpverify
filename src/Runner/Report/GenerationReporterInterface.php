<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Report;

use PHPVerify\Runner\Data\GenerationReportData;
use PHPVerify\Runner\Output\ReportOutputInterface;

/**
 * Writes the report of a test generation in one format.
 */
interface GenerationReporterInterface
{
    /**
     * Writes a report.
     *
     * @param GenerationReportData $report Report.
     * @param ReportOutputInterface $output Receives the report.
     */
    public function report(GenerationReportData $report, ReportOutputInterface $output): void;
}
