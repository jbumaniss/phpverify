<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Exception;

/**
 * Raised when source or a contract leaves the supported subset; always yields an unknown result.
 */
class UnsupportedException extends \RuntimeException
{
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
