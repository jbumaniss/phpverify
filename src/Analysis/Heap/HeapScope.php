<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PHPVerify\Analysis\Data\ClassModelData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Enum\VisibilityEnum;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Heap services of one analysis, shared by the program and contract compilers: the heap expressions read,
 * the class whose code is analysed, the classes whose objects the analysis reasons about, and the solver
 * constants and facts object state introduces.
 */
final class HeapScope
{
    private ?HeapData $heap = null;

    private ?string $classKey = null;

    private ?string $base = null;

    /** @var array<string, string> */
    private array $symbols = [];

    /** @var array<string, ClassModelData> */
    private array $touched = [];

    /**
     * Starts a new analysis, forgetting the classes and constants of the previous one.
     *
     * @param string|null $base Name prefix of the heap's solver constants; null models no object state.
     * @param string|null $classKey Lower-case fully qualified name of the class whose code is analysed, deciding which properties it may access; null outside classes.
     */
    public function begin(?string $base, ?string $classKey = null): void
    {
        $this->heap = null;
        $this->base = $base;
        $this->classKey = $classKey;
        $this->symbols = [];
        $this->touched = [];
    }

    /**
     * Returns the heap at the start of the analysis.
     *
     * @return HeapData|null Entry heap, or null when the analysis models no object state.
     */
    public function entry(): ?HeapData
    {
        return $this->base === null ? null : HeapData::initial($this->base);
    }

    /**
     * Runs a compilation reading the given heap.
     *
     * @template T
     * @param HeapData|null $heap Heap property reads use; null makes them unsupported.
     * @param \Closure(): T $compilation Compilation to run.
     * @return T Result of the compilation.
     */
    public function within(?HeapData $heap, \Closure $compilation): mixed
    {
        $outer = $this->heap;
        $this->heap = $heap;
        try {
            return $compilation();
        } finally {
            $this->heap = $outer;
        }
    }

    /**
     * Returns the heap property reads use.
     *
     * @return HeapData|null Current heap, or null where object state is not available.
     */
    public function current(): ?HeapData
    {
        return $this->heap;
    }

    /**
     * Returns the class whose code is analysed.
     *
     * @return string|null Lower-case fully qualified class name, or null outside classes.
     */
    public function scopeClass(): ?string
    {
        return $this->classKey;
    }

    /**
     * Tells whether the analysed code may access a property, as PHP's visibility rules decide.
     *
     * @param PropertyModelData $property Accessed property.
     * @return bool True for public properties and for properties of the analysed class.
     */
    public function mayAccess(PropertyModelData $property): bool
    {
        return $property->visibility === VisibilityEnum::Public || $this->classKey === $property->owner;
    }

    /**
     * Introduces a fresh solver constant.
     *
     * @param string $label Readable part of the name; characters other than letters, digits, dots and underscores become dots.
     * @param string $sort SMT sort.
     * @return string Constant name.
     */
    public function fresh(string $label, string $sort): string
    {
        $symbol = ($this->base ?? 'heap') . '.' . (count($this->symbols) + 1) . '.' . preg_replace('/[^A-Za-z0-9_.]/', '.', $label);
        $this->symbols[$symbol] = $sort;

        return $symbol;
    }

    /**
     * Records that the analysis reasons about objects of a class, so that its slots are declared.
     *
     * @param ClassModelData $class Class of the objects.
     */
    public function touch(ClassModelData $class): void
    {
        $this->touched[$class->key] = $class;
    }

    /**
     * Lists the classes whose objects the analysis reasons about.
     *
     * @return list<ClassModelData> Classes in order of first use.
     */
    public function touched(): array
    {
        return array_values($this->touched);
    }

    /**
     * Returns the solver constants object state introduced so far.
     *
     * @return array<string, string> Constant name mapped to its SMT sort; empty while no class is used.
     */
    public function symbols(): array
    {
        $entry = $this->entry();
        if ($entry === null || $this->touched === []) {
            return $this->symbols;
        }

        $symbols = [$entry->next => 'Int', $entry->classes => '(Array Int Int)'];
        foreach ($this->slots() as $property) {
            $symbols[$entry->entryValues($property)] = '(Array Int ' . $property->type->smtSort() . ')';
            $symbols[$entry->entryInitialization($property)] = '(Array Int Bool)';
        }

        return [...$symbols, ...$this->symbols];
    }

    /**
     * Builds the facts that hold of the entry heap whoever created its objects: references are positive, and
     * initialized properties hold values of their declared types.
     *
     * @param IntegerSemanticsInterface $integers Integer semantics defining integer ranges.
     * @return string Boolean SMT term; true while no class is used.
     */
    public function facts(IntegerSemanticsInterface $integers): string
    {
        $entry = $this->entry();
        if ($entry === null || $this->touched === []) {
            return SmtBuilder::true();
        }

        return SmtBuilder::and(
            SmtBuilder::apply('>=', $entry->next, SmtBuilder::integer(1)),
            ...array_map(static fn (PropertyModelData $property): string => $entry->typeFacts($property, $integers), $this->slots()),
        );
    }

    /**
     * Lists the property slots of the classes used.
     *
     * @return list<PropertyModelData> Properties of the touched classes.
     */
    private function slots(): array
    {
        return array_merge(...array_map(static fn (ClassModelData $class): array => array_values($class->properties), $this->touched()));
    }
}
