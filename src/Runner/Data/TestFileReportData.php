<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Data;

use PHPVerify\Runner\Enum\TestFileStateEnum;

/**
 * Outcome for one generated test file.
 */
final readonly class TestFileReportData
{
    /**
     * @param string $path Test file relative to the working directory, or absolute.
     * @param TestFileStateEnum $state What was found or done.
     * @param int $tests Number of tests the sources give; 0 for files they give none for.
     */
    public function __construct(public string $path, public TestFileStateEnum $state, public int $tests) {}
}
