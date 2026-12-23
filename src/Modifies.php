<?php

declare(strict_types=1);

namespace PHPVerify;

use Attribute;

/**
 * Declares state a function or method may change: `$this` or `$param` for every property of that object, or
 * `$this->property` or `$param->property` for one property. Objects the function creates may always be changed;
 * without this attribute, no existing object may.
 */
#[Attribute(Attribute::TARGET_FUNCTION | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class Modifies
{
    public function __construct(public string $target) {}
}
