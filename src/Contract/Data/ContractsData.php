<?php

declare(strict_types=1);

namespace PHPVerify\Contract\Data;

/**
 * Contract expressions declared on one function.
 */
final readonly class ContractsData
{
    /**
     * @param list<string> $requires Precondition expressions in PHP syntax.
     * @param list<string> $ensures Postcondition expressions in PHP syntax.
     * @param list<FrameTargetData> $modifies Declared modification targets; empty when no existing object may change.
     * @param list<ThrowsClauseData> $throws Permitted exceptions; empty when the function may only return.
     */
    public function __construct(
        public array $requires,
        public array $ensures,
        public array $modifies = [],
        public array $throws = [],
    ) {}
}
