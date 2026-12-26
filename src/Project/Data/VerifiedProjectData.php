<?php

declare(strict_types=1);

namespace PHPVerify\Project\Data;

use PHPVerify\Verification\VerificationScope;

/**
 * A verified project: its declarations, and the scope in which verified contracts may be relied on.
 */
final readonly class VerifiedProjectData
{
    /**
     * @param list<VerifiedFileData> $files Files in the given order.
     * @param VerificationScope $scope Scope holding the settled results.
     */
    public function __construct(public array $files, public VerificationScope $scope) {}
}
