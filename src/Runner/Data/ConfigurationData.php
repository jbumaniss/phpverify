<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Data;

/**
 * Selection of source files, and the place of generated tests, shared by every entry point.
 */
final readonly class ConfigurationData
{
    /**
     * @param list<string> $paths Files and directories to verify, relative to the working directory or absolute.
     * @param list<string> $excludes Paths or patterns left out, relative to the working directory or absolute.
     * @param TestLocationData|null $tests Place of generated tests, or null when none is configured.
     */
    public function __construct(public array $paths = [], public array $excludes = [], public ?TestLocationData $tests = null) {}
}
