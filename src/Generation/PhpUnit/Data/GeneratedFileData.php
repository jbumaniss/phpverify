<?php

declare(strict_types=1);

namespace PHPVerify\Generation\PhpUnit\Data;

/**
 * A rendered test file.
 */
final readonly class GeneratedFileData
{
    /**
     * @param string $path Path relative to the directory of the generated tests.
     * @param string $content Complete file content including the marker.
     * @param int $tests Number of data sets and single tests.
     * @param list<string> $undecided Beginnings of the names of the test methods that may lack tests only because their outcome was not established.
     */
    public function __construct(public string $path, public string $content, public int $tests, public array $undecided = []) {}
}
