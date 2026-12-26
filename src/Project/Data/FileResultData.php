<?php

declare(strict_types=1);

namespace PHPVerify\Project\Data;

use PHPVerify\VerificationResult;

/**
 * Results of the annotated declarations of one project file, or why the file could not be analysed.
 */
final readonly class FileResultData
{
    /**
     * @param string $path Path of the file.
     * @param list<VerificationResult> $results One result per annotated declaration, in source order.
     * @param string|null $error Why the file could not be parsed; null for an analysed file.
     */
    public function __construct(public string $path, public array $results, public ?string $error = null) {}
}
