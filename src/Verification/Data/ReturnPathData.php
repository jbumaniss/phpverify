<?php

declare(strict_types=1);

namespace PHPVerify\Verification\Data;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\ReturnPointData;

/**
 * One symbolic path on which a function returns, and what its contract says about the result there.
 */
final readonly class ReturnPathData
{
    /**
     * @param ReturnPointData $point Path condition, returned value and object state.
     * @param ExpressionData $ensured Postconditions and return refinements for the returned value.
     * @param string|null $admitted Boolean SMT condition that the contract admits the free result constant of the exploration on this path; null unless requested.
     */
    public function __construct(
        public ReturnPointData $point,
        public ExpressionData $ensured,
        public ?string $admitted = null,
    ) {}
}
