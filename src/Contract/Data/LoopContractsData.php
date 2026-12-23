<?php

declare(strict_types=1);

namespace PHPVerify\Contract\Data;

/**
 * Annotations of one loop.
 */
final readonly class LoopContractsData
{
    /**
     * @param list<string> $invariants Invariant expressions in PHP syntax, in declaration order.
     * @param string|null $variant Termination measure in PHP syntax, or null when none is declared.
     */
    public function __construct(
        public array $invariants,
        public ?string $variant,
    ) {}
}
