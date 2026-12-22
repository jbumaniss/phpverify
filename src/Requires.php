<?php

declare(strict_types=1);

namespace PHPVerify;

use Attribute;

#[Attribute(Attribute::TARGET_FUNCTION | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class Requires
{
    public function __construct(public string $expression) {}
}
