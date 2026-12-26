<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Completion;

use PHPVerify\Analysis\Data\CompletionData;

/**
 * Finally block, which PHP does not allow a break or continue to leave; returns and exceptions pass through it.
 */
final class FinallyBarrier implements CompletionFrameInterface
{
    /** @inheritDoc */
    public function receive(CompletionData $completion): CompletionData
    {
        return $completion->isJump() ? throw new \LogicException('A jump left a finally block.') : $completion;
    }
}
