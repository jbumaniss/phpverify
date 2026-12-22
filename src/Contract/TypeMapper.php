<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\Node;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Maps declared PHP types to symbolic sorts.
 */
class TypeMapper
{
    /**
     * Maps lowercase PHP type names to sorts; override to support more types.
     *
     * @return array<string, SortEnum> Type name mapped to sort.
     */
    protected function sorts(): array
    {
        return ['int' => SortEnum::Int, 'bool' => SortEnum::Bool];
    }

    /**
     * Returns the sort of a declared type.
     *
     * @param Node|null $type Declared type node; null when no type is declared.
     * @return SortEnum Sort of the type.
     * @throws UnsupportedException When the type is missing or not mapped.
     */
    public function sortFor(?Node $type): SortEnum
    {
        $name = $type instanceof Node\Identifier ? $type->toLowerString() : null;

        return $this->sorts()[$name] ?? throw new UnsupportedException('Only int and bool types are supported.');
    }
}
