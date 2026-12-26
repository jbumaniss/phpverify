<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ClassModelData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Type of references to objects of one final class declared in the analysed source.
 *
 * A value is the identity of an object, never its state: the state lives in the heap, so assigning or passing
 * a reference copies only the identity. Identity (`===`) compares references.
 */
final readonly class ObjectType implements TypeInterface
{
    /**
     * @param string $key Lower-case fully qualified class name.
     * @param string $className Fully qualified class name as declared.
     * @param ClassModelsInterface $classes Classes resolving the model.
     */
    public function __construct(public string $key, public string $className, private ClassModelsInterface $classes) {}

    /**
     * Returns the object type of a value's type, looking through a nullable type.
     *
     * @param TypeInterface $type Value type.
     * @return ObjectType|null Object type, or null for values that are not object references.
     */
    public static function of(TypeInterface $type): ?self
    {
        return match (true) {
            $type instanceof self => $type,
            $type instanceof NullableType && $type->inner instanceof self => $type->inner,
            default => null,
        };
    }

    /**
     * Returns the model of the class.
     *
     * @return ClassModelData Class model.
     * @throws UnsupportedException When objects of the class cannot be modelled.
     */
    public function model(): ClassModelData
    {
        return $this->classes->model($this->key);
    }

    /** @inheritDoc */
    public function name(): string
    {
        return $this->className;
    }

    /** @inheritDoc */
    public function smtSort(): string
    {
        return 'Int';
    }

    /** @inheritDoc */
    public function equals(TypeInterface $other): bool
    {
        return $other instanceof self && $other->key === $this->key;
    }

    /** @inheritDoc */
    public function domain(string $term, IntegerSemanticsInterface $integers): string
    {
        return SmtBuilder::apply('>=', $term, SmtBuilder::integer(1));
    }

    /** @inheritDoc */
    public function nullness(string $term): string
    {
        return SmtBuilder::false();
    }

    /** @inheritDoc */
    public function withoutNull(ExpressionData $value): ExpressionData
    {
        return $value;
    }

    /** @inheritDoc */
    public function falsy(string $term): string
    {
        return SmtBuilder::false();
    }

    /** @inheritDoc */
    public function stringValue(string $term): string
    {
        throw new UnsupportedException("Unsupported conversion of {$this->name()} to string.");
    }

    /** @inheritDoc */
    public function identical(string $left, string $right): string
    {
        return SmtBuilder::apply('=', $left, $right);
    }

    /** @inheritDoc */
    public function accept(ExpressionData $value): ExpressionData
    {
        return $value->sort->equals($this)
            ? $value
            : throw new UnsupportedException("Expected {$this->name()}, got {$value->sort->name()}.");
    }
}
