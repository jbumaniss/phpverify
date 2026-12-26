<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Completion;

use PHPVerify\Analysis\Data\CompletionData;
use PHPVerify\Analysis\Data\ReturnPointData;
use PHPVerify\Analysis\Data\ThrowPointData;

/**
 * Function body collecting the completions that end the function.
 */
final class FunctionFrame implements CompletionFrameInterface
{
    /** @var list<ReturnPointData> */
    private array $returns = [];

    /** @var list<ThrowPointData> */
    private array $throws = [];

    /** @inheritDoc */
    public function receive(CompletionData $completion): ?CompletionData
    {
        $state = $completion->state;
        $exception = $completion->exception();
        if ($exception !== null) {
            $this->throws[] = new ThrowPointData($state->path, $exception, $state->heap);

            return null;
        }

        $this->returns[] = new ReturnPointData($state->path, $completion->value ?? throw new \LogicException('A jump left the function body.'), $state->heap);

        return null;
    }

    /**
     * Returns the returns of the function.
     *
     * @return list<ReturnPointData> Every reachable return.
     */
    public function returns(): array
    {
        return $this->returns;
    }

    /**
     * Returns the exceptions leaving the function.
     *
     * @return list<ThrowPointData> Every reachable uncaught exception.
     */
    public function throws(): array
    {
        return $this->throws;
    }
}
