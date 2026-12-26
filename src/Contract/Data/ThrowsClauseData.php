<?php

declare(strict_types=1);

namespace PHPVerify\Contract\Data;

use PhpParser\Node\Name;

/**
 * One declaration of a permitted exception.
 */
final readonly class ThrowsClauseData
{
    /**
     * @param Name $exception Resolved name of the permitted class, which includes its subclasses.
     * @param string $ensures Condition in PHP syntax that holds when a matching exception leaves the function.
     */
    public function __construct(
        public Name $exception,
        public string $ensures,
    ) {}
}
