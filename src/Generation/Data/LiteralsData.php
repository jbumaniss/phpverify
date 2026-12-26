<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Data;

/**
 * Literals of a function's body and contracts, near which its behaviour is likely to change.
 */
final readonly class LiteralsData
{
    /**
     * @param list<int> $integers Distinct integers in order of appearance.
     * @param list<string> $strings Distinct strings in order of appearance.
     */
    public function __construct(public array $integers = [], public array $strings = []) {}
}
