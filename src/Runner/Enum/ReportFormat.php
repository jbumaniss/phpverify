<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Enum;

use PHPVerify\Runner\Data\ProblemData;
use PHPVerify\Runner\Report\GenerationReporterInterface;
use PHPVerify\Runner\Report\JsonGenerationReporter;
use PHPVerify\Runner\Report\JsonReporter;
use PHPVerify\Runner\Report\ReporterInterface;
use PHPVerify\Runner\Report\TextGenerationReporter;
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

    /**
     * Creates the reporter of test generation for this format.
     *
     * @return GenerationReporterInterface Reporter.
     */
    public function generationReporter(): GenerationReporterInterface
    {
        return match ($this) {
            self::Text => new TextGenerationReporter(),
            self::Json => new JsonGenerationReporter(),
        };
    }

    /**
     * Describes a format that does not exist.
     *
     * @param string $format Requested format.
     * @return ProblemData Problem naming the available formats.
     */
    public static function unknown(string $format): ProblemData
    {
        return new ProblemData("Unknown report format \"{$format}\"; use " . implode(' or ', array_column(self::cases(), 'value')) . '.');
    }
}
