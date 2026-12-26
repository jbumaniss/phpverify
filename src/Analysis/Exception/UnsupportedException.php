<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Exception;

/**
 * Raised when source or a contract leaves the supported subset; always yields an unknown result.
 */
class UnsupportedException extends \RuntimeException
{
    private ?int $sourceLine = null;

    /**
     * Records where the unsupported construct is; the first, innermost, location is kept.
     *
     * @param int $line Line of the analysed source.
     * @return static This exception.
     */
    public function locate(int $line): static
    {
        $this->sourceLine ??= $line;

        return $this;
    }

    /**
     * Returns where the unsupported construct is.
     *
     * @return int|null Line of the analysed source, or null when it was not raised by a statement.
     */
    public function sourceLine(): ?int
    {
        return $this->sourceLine;
    }

    /**
     * Builds the exception for a variable that may or may not exist, which is never read as absent.
     *
     * @param string $name Variable name without the dollar sign.
     * @return self Exception.
     */
    public static function potentiallyInitialized(string $name): self
    {
        return new self("Cannot establish whether \${$name} is initialized.");
    }
}
