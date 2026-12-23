<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

/**
 * States after evaluating a loop condition, with the effects of the condition applied.
 */
final readonly class ConditionBranchData
{
    /**
     * @param SymbolicStateData $whenTrue State assuming the condition holds.
     * @param SymbolicStateData|null $whenFalse State assuming it fails; null when the condition is absent and always holds.
     */
    public function __construct(
        public SymbolicStateData $whenTrue,
        public ?SymbolicStateData $whenFalse,
    ) {}
}
