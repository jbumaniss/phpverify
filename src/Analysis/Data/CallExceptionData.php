<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PHPVerify\Analysis\Type\ThrowableType;

/**
 * One way a call may throw instead of returning, abstracted by the callee's contract.
 */
final readonly class CallExceptionData
{
    /**
     * @param ThrowableType $exception What is known of the exception's class.
     * @param string $assumption Boolean SMT condition that holds when the call throws it, once the precondition holds.
     * @param HeapData|null $heap Object state when it leaves the callee; null when the call leaves it unchanged.
     */
    public function __construct(
        public ThrowableType $exception,
        public string $assumption,
        public ?HeapData $heap = null,
    ) {}
}
