<?php

declare(strict_types=1);

namespace PHPVerify;

final readonly class VerificationResult
{
    public function __construct(
        public string $name,
        public int $line,
        public VerificationStatus $status,
        public string $message,
        public ?string $counterexample = null,
    ) {}
}
