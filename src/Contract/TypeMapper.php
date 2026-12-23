<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\Node;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\TypeInterface;

/**
 * Maps declared PHP types to symbolic types: the mapped scalar types and their nullable forms (`?int`, `int|null`).
 */
class TypeMapper
{
    /**
     * Maps lowercase PHP type names to types; override to support more types.
     *
     * @return array<string, TypeInterface> Type name mapped to type.
     */
    protected function sorts(): array
    {
        return ['int' => SortEnum::Int, 'bool' => SortEnum::Bool, 'string' => new ByteStringType()];
    }

    /**
     * Returns the symbolic type of a declared type.
     *
     * @param Node|null $type Declared type node; null when no type is declared.
     * @return TypeInterface Type of the declaration.
     * @throws UnsupportedException When the type is missing or not mapped.
     */
    public function sortFor(?Node $type): TypeInterface
    {
        $nullable = $type instanceof Node\NullableType ? $type->type : $this->nonNullMember($type);

        return $nullable !== null ? new NullableType($this->named($nullable)) : $this->named($type);
    }

    /**
     * Returns the mapped type of a named type.
     *
     * @param Node|null $type Declared type node.
     * @return TypeInterface Mapped type.
     * @throws UnsupportedException When the type is not a mapped name.
     */
    protected function named(?Node $type): TypeInterface
    {
        $name = $type instanceof Node\Identifier ? $type->toLowerString() : null;

        return $this->sorts()[$name] ?? throw new UnsupportedException('Only int, bool and string types, optionally nullable, are supported.');
    }

    /**
     * Returns the other member of a two-member union with null, such as `int|null`.
     *
     * @param Node|null $type Declared type node.
     * @return Node|null Non-null member, or null for any other type.
     */
    private function nonNullMember(?Node $type): ?Node
    {
        $members = $type instanceof Node\UnionType ? $type->types : [];
        $others = array_values(array_filter($members, static fn (Node $member): bool => !($member instanceof Node\Identifier && $member->toLowerString() === 'null')));

        return count($members) === 2 && count($others) === 1 ? $others[0] : null;
    }
}
