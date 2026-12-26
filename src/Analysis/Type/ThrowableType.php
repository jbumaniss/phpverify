<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * What is known of an exception's class: exactly one class, or a class whose subclasses, seen or not, are possible
 * except those already ruled out. Only the class is modelled, never the message or other state.
 */
final readonly class ThrowableType extends AbstractOpaqueType
{
    /**
     * @param string $class Lower-case fully qualified class name.
     * @param bool $exact Whether the exception's class is that class rather than possibly a subclass.
     * @param list<string> $excluded Subclasses the exception is not an instance of.
     * @param ThrowableClassesInterface $classes Class relations.
     */
    private function __construct(
        public string $class,
        public bool $exact,
        public array $excluded,
        private ThrowableClassesInterface $classes,
    ) {}

    /**
     * Returns the type of an exception created by `new`.
     *
     * @param string $class Lower-case fully qualified class name.
     * @param ThrowableClassesInterface $classes Class relations.
     * @return self Exact type.
     */
    public static function exactly(string $class, ThrowableClassesInterface $classes): self
    {
        return new self($class, true, [], $classes);
    }

    /**
     * Returns the type of an exception that is an instance of a class.
     *
     * @param string $class Lower-case fully qualified class name.
     * @param ThrowableClassesInterface $classes Class relations.
     * @return self Upper bound, exact for final classes.
     */
    public static function instanceOf(string $class, ThrowableClassesInterface $classes): self
    {
        return new self($class, $classes->isFinal($class), [], $classes);
    }

    /**
     * Returns what is known of the exception when it is an instance of a class.
     *
     * Classes have one parent, so a class unrelated to the known one shares no instances with it.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return self|null Refined type; null when it cannot be an instance.
     */
    public function matching(string $class): ?self
    {
        return match (true) {
            $this->classes->isSubclass($this->class, $class) => $this,
            $this->exact || !$this->classes->isSubclass($class, $this->class) || $this->excludes($class) => null,
            default => new self($class, $this->classes->isFinal($class), $this->excludedBelow($class), $this->classes),
        };
    }

    /**
     * Returns what is known of the exception when it is not an instance of a class.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return self|null Refined type; null when it certainly is an instance.
     */
    public function without(string $class): ?self
    {
        return match (true) {
            $this->classes->isSubclass($this->class, $class) => null,
            $this->matching($class) === null => $this,
            default => new self($this->class, false, self::sorted([$class, ...array_diff($this->excluded, $this->excludedBelow($class))]), $this->classes),
        };
    }

    /** @inheritDoc */
    public function name(): string
    {
        return ($this->exact ? '' : 'instance of ') . $this->class;
    }

    /** @inheritDoc */
    public function equals(TypeInterface $other): bool
    {
        return $other instanceof self && $other->class === $this->class && $other->exact === $this->exact && $other->excluded === $this->excluded;
    }

    /** @inheritDoc */
    public function accept(ExpressionData $value): ExpressionData
    {
        return $value->sort->equals($this) ? $value : throw new UnsupportedException("Expected {$this->name()}, got {$value->sort->name()}.");
    }

    /**
     * Returns the exception as a value held by variables.
     *
     * @return ExpressionData Value carrying this type.
     */
    public function value(): ExpressionData
    {
        return new ExpressionData($this, self::TERM);
    }

    /**
     * Tells whether instances of a class are ruled out.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return bool True when the class or an ancestor is excluded.
     */
    private function excludes(string $class): bool
    {
        return array_filter($this->excluded, fn (string $excluded): bool => $this->classes->isSubclass($class, $excluded)) !== [];
    }

    /**
     * Lists the excluded classes that inherit from a class.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return list<string> Excluded subclasses in a canonical order.
     */
    private function excludedBelow(string $class): array
    {
        return self::sorted(array_filter($this->excluded, fn (string $excluded): bool => $this->classes->isSubclass($excluded, $class)));
    }

    /**
     * Orders class names so that equal sets compare equal.
     *
     * @param array<string> $classes Class names.
     * @return list<string> Sorted names.
     */
    private static function sorted(array $classes): array
    {
        sort($classes);

        return array_values($classes);
    }
}
