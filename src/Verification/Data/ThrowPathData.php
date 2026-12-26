<?php

declare(strict_types=1);

namespace PHPVerify\Verification\Data;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\ThrowPointData;

/**
 * One symbolic path on which an exception leaves a function, and what its contract says about it.
 */
final readonly class ThrowPathData
{
    /**
     * @param ThrowPointData $point Path condition, exception and object state.
     * @param ExpressionData $ensured Conditions the Throws declarations impose.
     * @param string|null $declared Most specific declared class every such exception belongs to, as written; null when none permits it.
     */
    public function __construct(
        public ThrowPointData $point,
        public ExpressionData $ensured,
        public ?string $declared,
    ) {}
}
