<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

/**
 * One evaluation of a call, abstracted by the callee's contract, and the object state it leaves.
 */
final readonly class CallInstanceData
{
    /**
     * @param string $precondition Boolean SMT condition the caller must establish before the call.
     * @param ExpressionData $result Value of the call: a fresh solver constant, or the exact value of a call PHP defines.
     * @param string $assumption Boolean SMT condition that holds for the result once the precondition holds.
     * @param list<CallExceptionData> $exceptions Ways the call may throw instead of returning the result; required, so that none is dropped unnoticed.
     * @param HeapData|null $heap Object state after the call; null when the call leaves it unchanged.
     * @param string $framed Boolean SMT condition that the caller may change everything the call may change.
     * @param string $invariants Boolean SMT condition that the objects the call receives satisfy their class invariants.
     */
    public function __construct(
        public string $precondition,
        public ExpressionData $result,
        public string $assumption,
        public array $exceptions,
        public ?HeapData $heap = null,
        public string $framed = 'true',
        public string $invariants = 'true',
    ) {}
}
