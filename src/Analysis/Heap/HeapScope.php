<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ClassModelData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\FrameData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\ObjectType;

/**
 * Heap services of one analysis, shared by the program and contract compilers: the heap and path expressions
 * read, the class whose code is analysed, the object under construction, the classes whose objects are trusted,
 * and the solver constants and facts object state introduces.
 *
 * Facts are conditions every real execution satisfies, such as a stored reference denoting an existing object;
 * each is recorded under the path condition it was derived on and assumed for the whole body.
 */
final class HeapScope
{
    private ?HeapData $heap = null;

    private string $path = 'true';

    private ?string $classKey = null;

    private ?string $base = null;

    private ?string $constructing = null;

    private ?ClassTrustInterface $trust = null;

    private ?FrameData $frame = null;

    /** @var array<string, true> */
    private array $relied = [];

    /** @var array<string, string> */
    private array $symbols = [];

    /** @var array<string, ClassModelData> */
    private array $touched = [];

    /** @var array<string, true> */
    private array $facts = [];

    private bool $observed = false;

    /** @var list<ClassModelData> */
    private array $classes = [];

    private bool $loopAbstracted = false;

    /**
     * @param LoopHeapEffects $loopEffects Decides which loops may change object state.
     */
    public function __construct(private readonly LoopHeapEffects $loopEffects = new LoopHeapEffects()) {}

    /**
     * Starts a new analysis, forgetting the classes, constants and facts of the previous one.
     *
     * @param string|null $base Name prefix of the heap's solver constants; null models no object state.
     * @param string|null $classKey Lower-case fully qualified name of the class whose code is analysed, deciding which properties it may access; null outside classes.
     * @param ClassTrustInterface|null $trust Classes whose objects are well-formed; null trusts none.
     * @param list<ClassModelData> $classes Every class whose objects the analysis may read, for abstracting loops.
     */
    public function begin(?string $base, ?string $classKey = null, ?ClassTrustInterface $trust = null, array $classes = []): void
    {
        $this->classes = $classes;
        $this->loopAbstracted = false;
        $this->heap = null;
        $this->path = SmtBuilder::true();
        $this->base = $base;
        $this->classKey = $classKey;
        $this->constructing = null;
        $this->trust = $trust;
        $this->frame = null;
        $this->relied = [];
        $this->symbols = [];
        $this->touched = [];
        $this->facts = [];
        $this->observed = false;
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
     * Declares the object a constructor creates, which is not well-formed until the constructor returns.
     *
     * @param string $reference SMT term of the object's reference.
     */
    public function construct(string $reference): void
    {
        $this->constructing = $reference;
    }

    /**
     * Returns the object under construction.
     *
     * @return string|null SMT term of its reference, or null outside constructors.
     */
    public function constructing(): ?string
    {
        return $this->constructing;
    }

    /**
     * Runs a compilation reading the given heap on the given path.
     *
     * @template T
     * @param HeapData|null $heap Heap property reads use; null makes them unsupported.
     * @param \Closure(): T $compilation Compilation to run.
     * @param string $path Path condition under which facts derived by the compilation hold.
     * @return T Result of the compilation.
     */
    public function within(?HeapData $heap, \Closure $compilation, string $path = 'true'): mixed
    {
        [$outerHeap, $outerPath] = [$this->heap, $this->path];
        [$this->heap, $this->path] = [$heap, $path];
        try {
            return $compilation();
        } finally {
            [$this->heap, $this->path] = [$outerHeap, $outerPath];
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
     * Tells whether the analysed code may read a property, as PHP's visibility rules decide.
     *
     * @param PropertyModelData $property Read property.
     * @return bool True when its visibility admits the analysed class.
     */
    public function mayRead(PropertyModelData $property): bool
    {
        return $property->visibility->admits($property->owner, $this->classKey);
    }

    /**
     * Tells whether the analysed code may write a property, or initialize it if it is readonly, as PHP's visibility
     * rules decide. Whether the object may change at all is decided separately by the frame.
     *
     * @param PropertyModelData $property Written property.
     * @return bool True when its set visibility admits the analysed class.
     */
    public function mayWrite(PropertyModelData $property): bool
    {
        return $property->setVisibility->admits($property->owner, $this->classKey);
    }

    /**
     * Declares what the analysed function may change.
     *
     * @param FrameData $frame Resolved modification targets.
     */
    public function restrict(FrameData $frame): void
    {
        $this->frame = $frame;
    }

    /**
     * Builds the condition that the analysed function may change a property, or every property, of an object.
     *
     * Without declared targets, only objects created after entry may change.
     *
     * @param string $reference SMT term of the object's reference.
     * @param PropertyModelData|null $property Changed property; null for every property.
     * @return string Boolean SMT term.
     */
    public function allows(string $reference, ?PropertyModelData $property): string
    {
        $entry = $this->entry() ?? throw new \LogicException('No heap.');

        return ($this->frame ?? new FrameData([], $entry->next))->allows($reference, $property);
    }

    /**
     * Returns the current path condition, under which facts derived now hold.
     *
     * @return string Boolean SMT term.
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * Builds the object state at the head of an arbitrary iteration of a loop.
     *
     * A loop that may change object state gets fresh storage for every property of every class: objects the function
     * may not change keep their values and initialization exactly, since every change is checked against the frame;
     * the others may hold any value, keep initialized readonly values and never become uninitialized. A loop that may
     * create objects also gets a fresh allocation counter. Object identities are never assumed stable across
     * iterations, so no single object keeps its state unless the frame excludes it or the invariant says so.
     *
     * @param Stmt $loop Loop statement.
     * @param HeapData $atEntry Heap where the loop is entered.
     * @return array{HeapData, string} Heap at the head, and what every iteration's head state satisfies.
     */
    public function abstractLoop(Stmt $loop, HeapData $atEntry): array
    {
        if (!$this->loopEffects->changes($loop)) {
            return [$atEntry, SmtBuilder::true()];
        }

        $head = $atEntry;
        $facts = [];
        if ($this->loopEffects->allocates($loop)) {
            $head = $head->withNext($this->fresh('loop.next', 'Int'));
            $facts[] = SmtBuilder::apply('>=', $head->next, $atEntry->next);
        }
        $classes = array_column([...$this->classes, ...$this->touched()], null, 'key');
        array_map($this->touch(...), $classes);
        $this->loopAbstracted = true;
        foreach ($classes as $class) {
            foreach ($class->properties as $property) {
                $values = $this->fresh('loop.' . $property->slot(), '(Array Int ' . $property->type->smtSort() . ')');
                $flags = $this->fresh('loop.i.' . $property->slot(), '(Array Int Bool)');
                $head = $head->withSlot($property, $values, $flags);
                $facts[] = $this->iterationFrame($property, $atEntry, $values, $flags);
            }
        }

        return [$head, SmtBuilder::and(...$facts)];
    }

    /**
     * Relates one property's storage at a loop head to its storage where the loop is entered.
     *
     * @param PropertyModelData $property Property.
     * @param HeapData $atEntry Heap where the loop is entered.
     * @param string $values Storage of the values at the head.
     * @param string $flags Storage of the initialization at the head.
     * @return string Boolean SMT term quantified over references.
     */
    private function iterationFrame(PropertyModelData $property, HeapData $atEntry, string $values, string $flags): string
    {
        $reference = SmtBuilder::unusedName('r!', [$values, $flags, $atEntry->values($property), $atEntry->initialization($property)]);
        $value = SmtBuilder::apply('select', $values, $reference);
        $initialized = SmtBuilder::apply('select', $flags, $reference);
        $before = $atEntry->read($property, $reference);
        $wasInitialized = $atEntry->isInitialized($property, $reference);
        $kept = SmtBuilder::or(
            $this->allows($reference, $property),
            SmtBuilder::and(SmtBuilder::apply('=', $value, $before), SmtBuilder::apply('=', $initialized, $wasInitialized)),
        );
        $grows = SmtBuilder::or(SmtBuilder::not($wasInitialized), $initialized);
        $fixed = $property->readonly ? SmtBuilder::or(SmtBuilder::not($wasInitialized), SmtBuilder::apply('=', $value, $before)) : SmtBuilder::true();

        return "(forall (({$reference} Int)) (! " . SmtBuilder::and($kept, $grows, $fixed) . " :pattern ({$value}) :pattern ({$initialized})))";
    }

    /**
     * Lists the classes whose well-formedness the analysis assumed before their trust was settled.
     *
     * @return list<string> Lower-case fully qualified class names.
     */
    public function relied(): array
    {
        return array_keys($this->relied);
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
     * @throws UnsupportedException When a loop was abstracted without this class, whose objects it may have changed.
     */
    public function touch(ClassModelData $class): void
    {
        if ($this->loopAbstracted && !isset($this->touched[$class->key])) {
            throw new UnsupportedException("Unsupported use of {$class->name} after a loop: the loop may have changed its objects.");
        }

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
     * Records a fact that holds on the current path of every real execution.
     *
     * @param string $fact Boolean SMT term.
     */
    public function assume(string $fact): void
    {
        $guarded = SmtBuilder::implies($this->path, $fact);
        if ($guarded !== SmtBuilder::true()) {
            $this->facts[$guarded] = true;
        }
    }

    /**
     * Records that the analysis read object state, whose values at entry may include states no execution reaches.
     */
    public function observe(): void
    {
        $this->observed = true;
    }

    /**
     * Tells whether the analysis read object state.
     *
     * @return bool True after some property read.
     */
    public function observed(): bool
    {
        return $this->observed;
    }

    /**
     * Tells whether objects of a class may be assumed to keep their class's guarantees, recording the reliance.
     *
     * @param ClassModelData $class Class of the objects.
     * @return bool True when the class is trusted.
     */
    public function trusts(ClassModelData $class): bool
    {
        $this->touch($class);
        if ($this->trust === null || !$this->trust->trusts($class)) {
            return false;
        }
        $this->relied[$class->key] = true;

        return true;
    }

    /**
     * Builds what every real execution guarantees about a value read from or stored in the heap: it lies in its type's
     * domain and, if it is an object reference, denotes an existing, well-formed object.
     *
     * @param ExpressionData $value Value of any type.
     * @param HeapData $heap Heap in which the value is observed.
     * @param IntegerSemanticsInterface $integers Integer semantics defining integer ranges.
     * @return string Boolean SMT term.
     */
    public function valueFacts(ExpressionData $value, HeapData $heap, IntegerSemanticsInterface $integers): string
    {
        return SmtBuilder::and($value->sort->domain($value->term, $integers), $this->objectFacts($value, $heap));
    }

    /**
     * Builds what every real execution guarantees about an object reference obtained in a heap: it denotes an
     * existing object of its class which, if the class is trusted, is well-formed.
     *
     * @param ExpressionData $value Value of any type.
     * @param HeapData $heap Heap in which the reference is observed.
     * @return string Boolean SMT term; true for values that are not object references.
     */
    public function objectFacts(ExpressionData $value, HeapData $heap): string
    {
        $type = ObjectType::of($value->sort);
        if ($type === null) {
            return SmtBuilder::true();
        }

        $reference = $value->sort instanceof NullableType ? SmtBuilder::nonNull($value->term) : $value->term;
        $facts = SmtBuilder::and($heap->isAllocated($type, $reference), $this->wellFormed($type, $heap, $reference));

        return $value->sort instanceof NullableType ? SmtBuilder::or($value->sort->nullness($value->term), $facts) : $facts;
    }

    /**
     * Builds the well-formedness of an object: if its class is trusted and the object is not under construction,
     * its guarded properties are initialized and satisfy their refinements.
     *
     * @param ObjectType $type Object type.
     * @param HeapData $heap Heap holding the object's state.
     * @param string $reference SMT term of the reference.
     * @return string Boolean SMT term; true for untrusted classes.
     */
    public function wellFormed(ObjectType $type, HeapData $heap, string $reference): string
    {
        $class = $type->model();
        $this->touch($class);
        if ($this->trust === null || !$this->trust->trusts($class)) {
            return SmtBuilder::true();
        }
        $this->relied[$class->key] = true;

        $state = SmtBuilder::and(...array_map(
            static fn (PropertyModelData $property): string => SmtBuilder::and($heap->isInitialized($property, $reference), $property->refinement($heap->read($property, $reference))),
            $class->guarded(),
        ));
        $exempt = $this->constructing !== null && $this->classKey === $class->key;

        return $exempt ? SmtBuilder::implies(SmtBuilder::not(SmtBuilder::apply('=', $reference, $this->constructing)), $state) : $state;
    }

    /**
     * Returns the solver constants object state introduced so far.
     *
     * @return array<string, string> Constant name mapped to its SMT sort; only fresh constants while no class is used.
     */
    public function symbols(): array
    {
        $entry = $this->entry();
        if ($entry === null) {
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
     * Builds the facts recorded so far, with the positivity of the entry allocation counter.
     *
     * @return string Boolean SMT term; true while no class is used.
     */
    public function facts(): string
    {
        $entry = $this->entry();
        if ($entry === null) {
            return SmtBuilder::true();
        }

        $stored = array_map(fn (PropertyModelData $property): string => $this->storedReferences($entry, $property), $this->slots());

        return SmtBuilder::and(SmtBuilder::apply('>=', $entry->next, SmtBuilder::integer(1)), ...$stored, ...array_keys($this->facts));
    }

    /**
     * Builds the fact that references stored at entry in an object slot denote objects that already exist, so that
     * objects allocated later are distinct from them however the heap is read.
     *
     * @param HeapData $entry Entry heap.
     * @param PropertyModelData $property Property of an object type.
     * @return string Boolean SMT term quantified over the objects existing at entry; true for other types.
     */
    private function storedReferences(HeapData $entry, PropertyModelData $property): string
    {
        $type = ObjectType::of($property->type);
        if ($type === null) {
            return SmtBuilder::true();
        }

        $values = $entry->values($property);
        $holder = SmtBuilder::unusedName('o!', [$values, $entry->next]);
        $value = new ExpressionData($property->type, SmtBuilder::apply('select', $values, $holder));
        $reference = $property->type instanceof NullableType ? SmtBuilder::nonNull($value->term) : $value->term;
        $existing = SmtBuilder::and(SmtBuilder::apply('>=', $reference, SmtBuilder::integer(1)), SmtBuilder::apply('<', $reference, $entry->next));
        $allocated = $property->type instanceof NullableType ? SmtBuilder::or($property->type->nullness($value->term), $existing) : $existing;
        $guard = SmtBuilder::and(
            SmtBuilder::apply('>=', $holder, SmtBuilder::integer(1)),
            SmtBuilder::apply('<', $holder, $entry->next),
            $entry->isInitialized($property, $holder),
        );

        return "(forall (({$holder} Int)) (! (=> {$guard} {$allocated}) :pattern ((select {$values} {$holder}))))";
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
