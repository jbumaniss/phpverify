<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Completion;

use PHPVerify\Analysis\Data\CompletionData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\CompletionEnum;

/**
 * Loop collecting the break and continue statements that target it.
 */
final class LoopFrame implements CompletionFrameInterface
{
    /** @var list<SymbolicStateData> */
    private array $breaks = [];

    /** @var list<SymbolicStateData> */
    private array $continues = [];

    /** @inheritDoc */
    public function receive(CompletionData $completion): ?CompletionData
    {
        if (!$completion->isJump()) {
            return $completion;
        }
        if ($completion->levels > 1) {
            return $completion->outward();
        }
        if ($completion->kind === CompletionEnum::Break) {
            $this->breaks[] = $completion->state;
        } else {
            $this->continues[] = $completion->state;
        }

        return null;
    }

    /**
     * Returns the states leaving the loop.
     *
     * @return list<SymbolicStateData> States at its breaks.
     */
    public function breaks(): array
    {
        return $this->breaks;
    }

    /**
     * Returns the states continuing with the next iteration.
     *
     * @return list<SymbolicStateData> States at its continues.
     */
    public function continues(): array
    {
        return $this->continues;
    }
}
