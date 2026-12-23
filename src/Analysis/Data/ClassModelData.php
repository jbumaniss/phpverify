<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PhpParser\Node\Stmt;

/**
 * The model of a final class declared in the analysed source: its instance properties and methods.
 */
final readonly class ClassModelData
{
    /**
     * @param string $key Lower-case fully qualified name.
     * @param string $name Fully qualified name as declared.
     * @param int $id Class tag of its objects in the heap, unique within the source.
     * @param Stmt\Class_ $declaration Class declaration.
     * @param array<string, PropertyModelData> $properties Instance properties by name.
     * @param array<string, Stmt\ClassMethod> $methods Methods by lower-case name.
     */
    public function __construct(
        public string $key,
        public string $name,
        public int $id,
        public Stmt\Class_ $declaration,
        public array $properties,
        public array $methods,
    ) {}

    /**
     * Returns a declared instance property.
     *
     * @param string $name Property name without the dollar sign.
     * @return PropertyModelData|null Property, or null when the class declares none of that name.
     */
    public function property(string $name): ?PropertyModelData
    {
        return $this->properties[$name] ?? null;
    }

    /**
     * Returns a declared method.
     *
     * @param string $name Method name in any case.
     * @return Stmt\ClassMethod|null Method, or null when the class declares none of that name.
     */
    public function method(string $name): ?Stmt\ClassMethod
    {
        return $this->methods[strtolower($name)] ?? null;
    }

    /**
     * Lists the properties whose state only the class's own code can change, so that well-formedness covers them.
     *
     * @return list<PropertyModelData> Properties that are not public and writable from outside.
     */
    public function guarded(): array
    {
        return array_values(array_filter($this->properties, static fn (PropertyModelData $property): bool => !$property->externallyMutable));
    }
}
