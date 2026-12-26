<?php

declare(strict_types=1);

namespace PHPVerify\Project\Data;

/**
 * One source file of a project, identified by the path its results are reported under.
 */
final readonly class SourceFileData
{
    /**
     * @param string $path Path identifying the file; it is not opened.
     * @param string $source PHP source code of the file.
     */
    public function __construct(public string $path, public string $source) {}
}
