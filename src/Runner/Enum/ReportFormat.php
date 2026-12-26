<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Enum;

use PHPVerify\Runner\Report\JsonReporter;
use PHPVerify\Runner\Report\ReporterInterface;
use PHPVerify\Runner\Report\TextReporter;

/**
 * Formats a run can be reported in.
 */
enum ReportFormat: string
{
    case Text = 'text';
    case Json = 'json';

    /**
     * Creates the reporter writing this format.
     *
     * @return ReporterInterface Reporter.
     */
    public function reporter(): ReporterInterface
    {
        return match ($this) {
            self::Text => new TextReporter(),
            self::Json => new JsonReporter(),
        };
    }
}
