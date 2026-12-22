<?php

declare(strict_types=1);

namespace PHPVerify;

/**
 * Outcome of verifying one function.
 */
enum VerificationStatus: string
{
    case Verified = 'verified';
    case Disproved = 'disproved';
    case Unknown = 'unknown';

    /**
     * Returns the process exit code reported for this outcome; the CLI uses the highest code.
     *
     * @return int 0 verified, 1 disproved, 2 unknown.
     */
    public function exitCode(): int
    {
        return match ($this) {
            self::Verified => 0,
            self::Disproved => 1,
            self::Unknown => 2,
        };
    }
}
