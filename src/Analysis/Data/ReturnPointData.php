<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

/**
 * A reachable return statement: the path reaching it, the returned value and the object state there.
 */
final readonly class ReturnPointData
{
    /**
     * @param string $path SMT path condition, including safety of the returned value.
     * @param ExpressionData $value Returned symbolic value.
     * @param HeapData|null $heap Object state at the return; null where no object state is modelled.
     */
    public function __construct(
        public string $path,
        public ExpressionData $value,
        public ?HeapData $heap = null,
    ) {}
}
