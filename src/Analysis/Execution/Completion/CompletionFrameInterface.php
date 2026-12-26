<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Completion;

use PHPVerify\Analysis\Data\CompletionData;

/**
 * Enclosing construct that may intercept abrupt completions of the statements it contains.
 */
interface CompletionFrameInterface
{
    /**
     * Receives a completion leaving the construct's statements.
     *
     * @param CompletionData $completion Completion.
     * @return CompletionData|null Completion passed on to the next enclosing construct; null when intercepted.
     */
    public function receive(CompletionData $completion): ?CompletionData;
}
