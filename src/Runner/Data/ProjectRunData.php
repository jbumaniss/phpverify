<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Data;

use PHPVerify\Project\Data\VerifiedProjectData;

/**
 * A verified selection of sources with whatever could not be analysed.
 */
final readonly class ProjectRunData
{
    /**
     * @param VerifiedProjectData|null $project Verified project; null when nothing was verified.
     * @param list<ProblemData> $problems What could not be analysed.
     */
    public function __construct(public ?VerifiedProjectData $project, public array $problems) {}
}
