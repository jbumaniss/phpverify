<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Data;

use PHPVerify\Generation\Value\ObjectValue;

/**
 * States of one class found by method calls, and what was not explored.
 */
final readonly class StateSelectionData
{
    /**
     * @param list<ObjectValue> $objects Objects in distinct states.
     * @param list<string> $notes What was not explored, and why.
     * @param bool $complete False when states may be missing because a declaration is not verified.
     */
    public function __construct(public array $objects, public array $notes, public bool $complete) {}
}
