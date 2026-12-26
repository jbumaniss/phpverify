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

    /**
     * Lists the states leaving the loop because the condition fails.
     *
     * @return list<SymbolicStateData> The state where the condition fails, if it can.
     */
    public function exits(): array
    {
        return $this->whenFalse === null ? [] : [$this->whenFalse];
    }
}
