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
     * @param array<string, list<ObjectValue>> $objects Distinct objects in order of preference by class key.
     * @param array<string, string> $obstacles Why no object could be constructed, by class key.
     */
    public function __construct(public LiteralsData $literals = new LiteralsData(), public array $objects = [], public array $obstacles = []) {}
}
