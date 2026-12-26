<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Data;

use PHPVerify\Project\Data\SourceFileData;

/**
 * Source files selected for one run, with what could not be read.
 */
final readonly class SourceSelectionData
{
    /**
     * @param list<SourceFileData> $files Distinct files in the order they were found.
     * @param list<ProblemData> $problems Unknown or unreadable paths.
     */
    public function __construct(public array $files, public array $problems) {}
}
