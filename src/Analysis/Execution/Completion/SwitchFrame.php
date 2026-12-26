<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Completion;

use PHPVerify\Analysis\Data\CompletionData;
use PHPVerify\Analysis\Data\SymbolicStateData;

/**
 * Receives the jumps of one switch statement, where `continue` leaves the switch as `break` does.
 */
final class SwitchFrame implements JumpTargetInterface
{
    /** @var list<SymbolicStateData> */
    private array $exits = [];

    /** @inheritDoc */
    public function receive(CompletionData $completion): ?CompletionData
    {
        if (!$completion->isJump()) {
            return $completion;
        }

        if ($completion->levels > 1) {
            return $completion->outward();
        }

        $this->exits[] = $completion->state;

        return null;
    }

    /**
     * Returns the states leaving the switch by a jump.
     *
     * @return list<SymbolicStateData> States in the order received.
     */
    public function exits(): array
    {
        return $this->exits;
    }
}
