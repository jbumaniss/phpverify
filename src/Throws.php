<?php

declare(strict_types=1);

namespace PHPVerify;

use Attribute;

/**
 * Permits a function or method to end by throwing an exception of a class or one of its subclasses.
 *
 * `$ensures` describes the state when such an exception leaves the function, over the parameters, `$this` and
 * `old()`. Every declaration whose class matches the exception applies. An exception no declaration permits is not
 * verified. Ensures describes normal returns only.
 */
#[Attribute(Attribute::TARGET_FUNCTION | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class Throws
{
    /**
     * @param class-string<\Throwable> $exception Permitted exception class.
     * @param string $ensures Condition that holds when the exception is thrown.
     */
    public function __construct(public string $exception, public string $ensures = 'true') {}
}
