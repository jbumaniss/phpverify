<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

/**
 * A reachable return statement: the path reaching it and the returned value.
 */
final readonly class ReturnPointData
{
    /**
     * @param string $path SMT path condition, including safety of the returned value.
     * @param ExpressionData $value Returned symbolic value.
     */
    public function __construct(
        public string $path,
        public ExpressionData $value,
    ) {}
}
