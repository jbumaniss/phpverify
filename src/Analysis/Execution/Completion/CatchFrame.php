<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Completion;

use PHPVerify\Analysis\Data\CompletionData;

/**
 * Block of a try statement collecting the exceptions thrown in it, before any catch clause is matched.
 */
final class CatchFrame implements CompletionFrameInterface
{
    /** @var list<CompletionData> */
    private array $throws = [];

    /** @inheritDoc */
    public function receive(CompletionData $completion): ?CompletionData
    {
        if ($completion->exception() === null) {
            return $completion;
        }

        $this->throws[] = $completion;

        return null;
    }

    /**
     * Returns the exceptions thrown in the block.
     *
     * @return list<CompletionData> Exceptional completions.
     */
    public function throws(): array
    {
        return $this->throws;
    }
}
