<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PHPVerify\Analysis\Type\ThrowableType;

/**
 * An exception leaving a function: the path reaching it, what is known of its class and the object state there.
 */
final readonly class ThrowPointData
{
    /**
     * @param string $path SMT path condition.
     * @param ThrowableType $exception Known class of the exception.
     * @param HeapData|null $heap Object state when it leaves; null where no object state is modelled.
     */
    public function __construct(
        public string $path,
        public ThrowableType $exception,
        public ?HeapData $heap = null,
    ) {}
}
