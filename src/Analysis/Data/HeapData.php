<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ObjectType;

/**
 * Immutable symbolic heap of one execution path: the state of every object, the single owner of object state.
 *
 * Each property slot is an SMT array from object references to values, with a separate array recording which
 * objects have the property initialized. A slot the path has not changed holds the solver constants of the
 * entry heap, named after the slot, so a body pays only for the slots it uses. References are positive integers; the objects allocated so far are
 * those below the allocation counter, so an allocation is distinct from every object that exists before it,
 * including parameters and objects reachable through properties. An unchanging array maps each reference to
 * the tag of its object's class.
 */
final readonly class HeapData
{
    /**
     * @param string $base Name prefix of the entry heap's solver constants.
     * @param string $next SMT integer term: every allocated reference is positive and below it.
     * @param string $classes SMT term of the array from references to class tags.
     * @param array<string, string> $values SMT array term of each property slot the path changed.
     * @param array<string, string> $initialized SMT array term recording, per slot the path changed, which objects have the property initialized.
     * @param HeapData|null $entry Heap at the start of the contract frame, read by `\PHPVerify\old()`; null when this heap is that start.
     */
    public function __construct(
        public string $base,
        public string $next,
        public string $classes,
        public array $values = [],
        public array $initialized = [],
        public ?HeapData $entry = null,
    ) {}

    /**
     * Creates the heap at the start of an analysis.
     *
     * @param string $base Name prefix of its solver constants, such as `v_heap`.
     * @return self Heap whose every term is a solver constant.
     */
    public static function initial(string $base): self
    {
        return new self($base, $base . '.next', $base . '.classes');
    }

    /**
     * Returns the solver constant holding a slot's values at entry.
     *
     * @param PropertyModelData $property Property.
     * @return string Constant name.
     */
    public function entryValues(PropertyModelData $property): string
    {
        return "{$this->base}.c{$property->ownerId}.{$property->name}";
    }

    /**
     * Returns the solver constant recording which objects have a slot's property initialized at entry.
     *
     * @param PropertyModelData $property Property.
     * @return string Constant name.
     */
    public function entryInitialization(PropertyModelData $property): string
    {
        return "{$this->base}.i.c{$property->ownerId}.{$property->name}";
    }

    /**
     * Returns the heap at the start of the contract frame.
     *
     * @return HeapData Entry snapshot.
     */
    public function entry(): self
    {
        return $this->entry ?? $this;
    }

    /**
     * Returns a copy whose contract frame starts at the given heap.
     *
     * @param HeapData $entry Heap `\PHPVerify\old()` reads.
     * @return self Heap with the new entry snapshot.
     */
    public function withEntry(self $entry): self
    {
        return new self($this->base, $this->next, $this->classes, $this->values, $this->initialized, $entry->entry());
    }

    /**
     * Returns this heap as the start of a new frame, against which `old()` evaluates.
     *
     * @return self Heap that is its own entry.
     */
    public function asEntry(): self
    {
        return new self($this->base, $this->next, $this->classes, $this->values, $this->initialized);
    }

    /**
     * Returns the heap after an unknown change of one property of an object, where a condition holds.
     *
     * The property takes an arbitrary value and may become initialized; nothing else changes, and an initialized
     * readonly property keeps its value.
     *
     * @param PropertyModelData $property Changed property.
     * @param string $reference SMT term of the object's reference.
     * @param string $condition Boolean SMT term under which the change happens.
     * @param string $value SMT term of the new value, of the property's sort.
     * @param string $initializes Boolean SMT term that an uninitialized property becomes initialized.
     * @return self Changed heap.
     */
    public function withChanged(PropertyModelData $property, string $reference, string $condition, string $value, string $initializes): self
    {
        $initialized = $this->isInitialized($property, $reference);
        $changes = $property->readonly ? SmtBuilder::and($condition, SmtBuilder::not($initialized)) : $condition;
        $values = $this->values($property);
        $flags = $this->initialization($property);

        return $this->withSlot(
            $property,
            SmtBuilder::apply('ite', $changes, SmtBuilder::apply('store', $values, $reference, $value), $values),
            SmtBuilder::apply('ite', $changes, SmtBuilder::apply('store', $flags, $reference, SmtBuilder::or($initialized, $initializes)), $flags),
        );
    }

    /**
     * Builds the value of a property of an object.
     *
     * @param PropertyModelData $property Property.
     * @param string $reference SMT term of the object reference.
     * @return string SMT term of the value, meaningful where the property is initialized.
     */
    public function read(PropertyModelData $property, string $reference): string
    {
        return SmtBuilder::apply('select', $this->values($property), $reference);
    }

    /**
     * Builds the condition that a property of an object is initialized.
     *
     * @param PropertyModelData $property Property.
     * @param string $reference SMT term of the object reference.
     * @return string Boolean SMT term.
     */
    public function isInitialized(PropertyModelData $property, string $reference): string
    {
        return SmtBuilder::apply('select', $this->initialization($property), $reference);
    }

    /**
     * Returns the array of a slot's values.
     *
     * @param PropertyModelData $property Property.
     * @return string SMT array term.
     */
    public function values(PropertyModelData $property): string
    {
        return $this->values[$property->slot()] ?? $this->entryValues($property);
    }

    /**
     * Returns the array recording which objects have a property initialized.
     *
     * @param PropertyModelData $property Property.
     * @return string SMT array term.
     */
    public function initialization(PropertyModelData $property): string
    {
        return $this->initialized[$property->slot()] ?? $this->entryInitialization($property);
    }

    /**
     * Returns a copy in which a property of an object holds a value and is initialized.
     *
     * @param PropertyModelData $property Property.
     * @param string $reference SMT term of the object reference.
     * @param string $value SMT term of the value.
     * @return self Updated heap.
     */
    public function withStored(PropertyModelData $property, string $reference, string $value): self
    {
        return $this
            ->withSlot($property, SmtBuilder::apply('store', $this->values($property), $reference, $value), $this->initialization($property))
            ->withInitialized($property, $reference, true);
    }

    /**
     * Returns a copy in which a property of an object is or is not initialized, keeping its value.
     *
     * @param PropertyModelData $property Property.
     * @param string $reference SMT term of the object reference.
     * @param bool $initialized Whether the property is initialized.
     * @return self Updated heap.
     */
    public function withInitialized(PropertyModelData $property, string $reference, bool $initialized): self
    {
        $flag = $initialized ? SmtBuilder::true() : SmtBuilder::false();

        return $this->withSlot($property, $this->values($property), SmtBuilder::apply('store', $this->initialization($property), $reference, $flag));
    }

    /**
     * Returns a copy in which a slot has the given arrays.
     *
     * @param PropertyModelData $property Property.
     * @param string $values SMT array term of the values.
     * @param string $initialized SMT array term of the initialization flags.
     * @return self Updated heap.
     */
    public function withSlot(PropertyModelData $property, string $values, string $initialized): self
    {
        return new self(
            $this->base,
            $this->next,
            $this->classes,
            [...$this->values, $property->slot() => $values],
            [...$this->initialized, $property->slot() => $initialized],
            $this->entry(),
        );
    }

    /**
     * Returns a copy with another allocation counter.
     *
     * @param string $next SMT integer term.
     * @return self Updated heap.
     */
    public function withNext(string $next): self
    {
        return new self($this->base, $next, $this->classes, $this->values, $this->initialized, $this->entry());
    }

    /**
     * Builds the condition that a reference denotes an existing object of a class.
     *
     * @param ObjectType $type Object type.
     * @param string $reference SMT term of the reference.
     * @return string Boolean SMT term.
     */
    public function isAllocated(ObjectType $type, string $reference): string
    {
        return SmtBuilder::and(
            SmtBuilder::apply('>=', $reference, SmtBuilder::integer(1)),
            SmtBuilder::apply('<', $reference, $this->next),
            SmtBuilder::apply('=', SmtBuilder::apply('select', $this->classes, $reference), SmtBuilder::integer($type->model()->id)),
        );
    }

    /**
     * Returns the heap after allocating an object: its reference is the allocation counter, which then advances.
     *
     * @param ClassModelData $class Class of the new object.
     * @param string|null $next SMT term of the counter after the allocation and whatever allocations follow before the next observation; null advances it by one.
     * @return array{string, self, string} Reference, heap with the advanced counter, and the condition that the reference denotes an object of the class.
     */
    public function allocate(ClassModelData $class, ?string $next = null): array
    {
        $reference = $this->next;
        $advanced = $next ?? SmtBuilder::apply('+', $this->next, SmtBuilder::integer(1));
        $fact = SmtBuilder::and(
            SmtBuilder::apply('>', $advanced, $reference),
            SmtBuilder::apply('=', SmtBuilder::apply('select', $this->classes, $reference), SmtBuilder::integer($class->id)),
        );

        return [$reference, $this->withNext($advanced), $fact];
    }

    /**
     * Tells whether two heaps have the same terms, so that no object state differs.
     *
     * @param HeapData $other Heap to compare.
     * @return bool True when every term is identical.
     */
    public function sameAs(self $other): bool
    {
        return $this->base === $other->base
            && $this->next === $other->next
            && $this->classes === $other->classes
            && $this->values === $other->values
            && $this->initialized === $other->initialized;
    }
}
