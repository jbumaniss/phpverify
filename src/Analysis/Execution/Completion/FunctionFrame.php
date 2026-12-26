<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Completion;

use PHPVerify\Analysis\Data\CompletionData;
use PHPVerify\Analysis\Data\ReturnPointData;
use PHPVerify\Analysis\Enum\CompletionEnum;

/**
 * Function body collecting the completions that end the function.
 */
final class FunctionFrame implements CompletionFrameInterface
{
    /** @var list<ReturnPointData> */
    private array $returns = [];

    /** @inheritDoc */
    public function receive(CompletionData $completion): ?CompletionData
    {
        $value = $completion->value ?? throw new \LogicException('A jump left the function body.');
        match ($completion->kind) {
            CompletionEnum::Return => $this->returns[] = new ReturnPointData($completion->state->path, $value, $completion->state->heap),
            default => throw new \LogicException('Unexpected completion of a function body.'),
        };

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
}
