<?php

declare(strict_types=1);

namespace PHPVerify;

use Attribute;

/**
 * Declares a class invariant over `$this`: it holds for every object of the class whenever no method is running on
 * that object. It may read only private, protected or readonly properties of `$this` that do not hold objects.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class Invariant
{
    public function __construct(public string $expression) {}
}
