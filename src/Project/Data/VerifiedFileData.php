<?php

declare(strict_types=1);

namespace PHPVerify\Project\Data;

/**
 * The annotated declarations of one file with their results.
 */
final readonly class VerifiedFileData
{
    /**
     * @param string $path Path as given.
     * @param list<VerifiedDeclarationData> $declarations Declarations in source order; empty when the file has an error.
     * @param string|null $error Why the file could not be parsed, or null.
     */
    public function __construct(public string $path, public array $declarations, public ?string $error = null) {}

    /**
     * Reduces the file to its results.
     *
     * @return FileResultData Results in source order.
     */
    public function results(): FileResultData
    {
        return new FileResultData($this->path, array_map(static fn (VerifiedDeclarationData $declaration) => $declaration->result, $this->declarations), $this->error);
    }
}
