<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Data;

use PHPVerify\Generation\Value\ObjectValue;

/**
 * What the inputs of one function are made of besides fixed values.
 */
final readonly class MaterialData
{
    /**
     * @param LiteralsData $literals Literals near which behaviour is likely to change.
     * @param array<string, list<ObjectValue>> $objects Objects in distinct states in order of preference by class key.
     * @param array<string, string> $obstacles Why no object could be constructed, by class key.
     * @param list<string> $notes Which states of objects were not explored, and why.
     * @param bool $complete Whether everything missing certainly cannot be had; false when it might be with other declarations verified.
     */
    public function __construct(public LiteralsData $literals = new LiteralsData(), public array $objects = [], public array $obstacles = [], public array $notes = [], public bool $complete = true) {}
}
