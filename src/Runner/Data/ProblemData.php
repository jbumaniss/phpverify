<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Data;

/**
 * Reason why part of a run could not be analysed; it makes the whole run unknown.
 */
final readonly class ProblemData
{
    /**
     * @param string $message Human-readable explanation.
     * @param string|null $path File or directory the problem is about; null for the run as a whole.
     */
    public function __construct(public string $message, public ?string $path = null) {}
}
