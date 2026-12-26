<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\Node;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\ClassModelsInterface;
use PHPVerify\Analysis\Type\EnumModelsInterface;
use PHPVerify\Analysis\Type\EnumType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Contract\Data\DeclaredTypeData;
use PHPVerify\Contract\PhpDoc\PhpDocTypeParser;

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

    private ?ClassModelsInterface $classes = null;

    private ?EnumModelsInterface $enums = null;

    private ?EnumType $self = null;

    /**
     * @param PhpDocTypeParser $documentation Parser of PHPDoc types, which give array element types.
     */
    public function __construct(private PhpDocTypeParser $documentation = new PhpDocTypeParser()) {}

    /**
     * Returns a copy that maps class names to the object types of the given classes.
     *
     * @param ClassModelsInterface $classes Classes of the analysed source.
     * @return static Mapper resolving class types.
     */
    public function withClasses(ClassModelsInterface $classes): static
    {
        $copy = clone $this;
        $copy->classes = $classes;

        return $copy;
    }

    /**
     * Returns a copy that maps enum names to the types of the given enums.
     *
     * @param EnumModelsInterface $enums Enums of the analysed source.
     * @return static Mapper resolving enum types.
     */
    public function withEnums(EnumModelsInterface $enums): static
    {
        $copy = clone $this;
        $copy->enums = $enums;
        $copy->documentation = $this->documentation->withEnums($enums);

        return $copy;
    }

    /**
     * Returns a copy for the types of one method, in which `self` and `static` denote the enum declaring it.
     *
     * @param Node\Stmt\ClassMethod $method Method declaration.
     * @return static Mapper; methods of classes keep relative names unsupported.
     */
    public function within(Node\Stmt\ClassMethod $method): static
    {
        $copy = clone $this;
        $copy->self = $this->enums?->declaring($method);

        return $copy;
    }

    /**
     * Returns the declared type of a parameter or return value from its native type and PHPDoc type.
     *
     * A native `array` or `?array` needs a PHPDoc array type of the same nullability, such as `list<int>`, which
     * gives the element type and refinements; for other native types the PHPDoc type is not used.
     *
     * @param Node|null $native Native type node; null when none is declared.
     * @param string|null $documented PHPDoc type; null without a tag.
     * @return DeclaredTypeData Declared type.
     * @throws UnsupportedException When the type is not supported or an array lacks a matching PHPDoc type.
     */
    public function declared(?Node $native, ?string $documented): DeclaredTypeData
    {
        $nullable = $native instanceof Node\NullableType ? $native->type : $this->nonNullMember($native);
        $array = $nullable ?? $native;
        if (!($array instanceof Node\Identifier && $array->toLowerString() === 'array')) {
            return new DeclaredTypeData($this->sortFor($native));
        }

        $declared = $documented === null
            ? throw new UnsupportedException('An array type needs a PHPDoc element type, such as list<int> or array<string, int>.')
            : $this->documentation->parse($documented);
        $expected = $nullable === null ? ArrayType::class : NullableType::class;
        $inner = $declared->type instanceof NullableType ? $declared->type->inner : $declared->type;

        return $declared->type instanceof $expected && $inner instanceof ArrayType
            ? $declared
            : throw new UnsupportedException("PHPDoc type {$documented} does not match the declared array type.");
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
     * @throws UnsupportedException When the type is not a mapped name or a supported enum or class of the analysed source.
     */
    protected function named(?Node $type): TypeInterface
    {
        $enum = match (true) {
            !$type instanceof Node\Name => null,
            in_array($type->toLowerString(), ['self', 'static'], true) => $this->self,
            default => $this->enums?->find($type->toLowerString()),
        };
        if ($enum !== null) {
            return $enum;
        }
        if ($type instanceof Node\Name && $this->classes !== null) {
            return $this->classes->objectType($type);
        }
        $name = $type instanceof Node\Identifier ? $type->toLowerString() : null;

        return $this->sorts()[$name] ?? throw new UnsupportedException('Only int, bool, string, array, enum and final class types, optionally nullable, are supported.');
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
