<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Data;

/**
 * What one entry point asks the runner to verify, as written by the user.
 */
final readonly class RunRequestData
{
    /**
     * @param string $workingDirectory Absolute directory that relative paths and the default configuration file are looked up in.
     * @param list<string> $paths Files and directories to verify; empty uses the configured paths.
     * @param list<string> $excludes Paths left out in addition to the configured ones.
     * @param string|null $configurationFile Configuration file; null uses `phpverify.json` of the working directory when it exists.
     * @param string $format Report format, one of the {@see \PHPVerify\Runner\Enum\ReportFormat} values.
     */
    public function __construct(
        public string $workingDirectory,
        public array $paths = [],
        public array $excludes = [],
        public ?string $configurationFile = null,
        public string $format = 'text',
    ) {}
}
