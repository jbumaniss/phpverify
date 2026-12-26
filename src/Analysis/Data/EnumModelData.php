<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PHPVerify\Analysis\Type\TypeInterface;

/**
 * The finite set of cases of one enum declared in the analysed source, in declaration order.
 */
final readonly class EnumModelData
{
    /**
     * @param string $key Lower-case fully qualified enum name.
     * @param string $name Fully qualified enum name as declared.
     * @param TypeInterface|null $backing Type of the backing values; null for a unit enum.
     * @param array<string, int|string|null> $cases Backing value by case name; null values for a unit enum.
     */
    public function __construct(
        public string $key,
        public string $name,
        public ?TypeInterface $backing,
        public array $cases,
    ) {}

    /**
     * Returns the position of a case, which represents it.
     *
     * @param string $case Case name, which PHP compares case-sensitively.
     * @return int|null Zero-based position in declaration order, or null when the enum has no such case.
     */
    public function position(string $case): ?int
    {
        $position = array_search($case, array_map(strval(...), array_keys($this->cases)), true);

        return $position === false ? null : $position;
    }
}
