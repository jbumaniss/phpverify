<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Completion;

use PHPVerify\Analysis\Data\CompletionData;

/**
 * Try statement holding back every abrupt completion until its finally block has run.
 */
final class FinallyFrame implements CompletionFrameInterface
{
    /** @var list<CompletionData> */
    private array $pending = [];

    /** @inheritDoc */
    public function receive(CompletionData $completion): ?CompletionData
    {
        $this->pending[] = $completion;

        return null;
    }

    /**
     * Returns the completions waiting for the finally block.
     *
     * @return list<CompletionData> Returns, exceptions, breaks and continues.
     */
    public function pending(): array
    {
        return $this->pending;
    }
}
