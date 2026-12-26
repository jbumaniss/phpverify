<?php

declare(strict_types=1);

namespace PHPVerify\Verification\Data;

use PHPVerify\Analysis\Type\ThrowableType;

/**
 * One way a call may throw, as its callee's contract describes it.
 */
final readonly class ExceptionalOutcomeData
{
    /**
     * @param ThrowableType $exception What is known of the exception's class.
     * @param list<string> $ensures Conditions in PHP syntax that hold when it leaves the callee.
     */
    public function __construct(
        public ThrowableType $exception,
        public array $ensures,
    ) {}
}
