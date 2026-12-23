<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * PHP array whose values all have one type: an ordered map from int and string keys, as PhpArraySmt models it.
 *
 * Lists and maps share this type; `list<T>` and key types are refinements of a declaration, not of the type,
 * because writes can change them. Keys are converted as PHP converts them: ints stay ints and canonical decimal
 * strings become ints; other key types are not supported. The empty array literal has the element type never,
 * so its first stored element decides the element type.
 */
final readonly class ArrayType implements TypeInterface, OffsetReadableInterface, OffsetWritableInterface
{
    /**
     * @param TypeInterface $value Type of every value.
     */
    public function __construct(public TypeInterface $value) {}

    /**
     * Returns the type of the empty array literal.
     *
     * @return self Array of never.
     */
    public static function empty(): self
    {
        return new self(new NeverType());
    }

    /** @inheritDoc */
    public function name(): string
    {
        return "array<{$this->value->name()}>";
    }

    /** @inheritDoc */
    public function smtSort(): string
    {
        return PhpArraySmt::sort($this->value->smtSort());
    }

    /** @inheritDoc */
    public function equals(TypeInterface $other): bool
    {
        return $other instanceof self && $this->value->equals($other->value);
    }

    /** @inheritDoc */
    public function domain(string $term, IntegerSemanticsInterface $integers): string
    {
        return PhpArraySmt::wellFormed($term, fn (string $value): string => $this->value->domain($value, $integers));
    }

    /** @inheritDoc */
    public function nullness(string $term): string
    {
        return SmtBuilder::false();
    }

    /** @inheritDoc */
    public function withoutNull(ExpressionData $value): ExpressionData
    {
        return $value->requireSort($this);
    }

    /**
     * The empty array is falsy.
     *
     * @inheritDoc
     */
    public function falsy(string $term): string
    {
        return SmtBuilder::apply('=', PhpArraySmt::count($term), '0');
    }

    /**
     * PHP converts an array to "Array" with a warning, which is not supported.
     *
     * @inheritDoc
     */
    public function stringValue(string $term): string
    {
        throw new UnsupportedException('Unsupported conversion of an array to a string.');
    }

    /** @inheritDoc */
    public function identical(string $left, string $right): string
    {
        return PhpArraySmt::identical($left, $right, fn (string $l, string $r): string => $this->value->identical($l, $r));
    }

    /**
     * Accepts arrays of this type and the empty array literal.
     *
     * @inheritDoc
     */
    public function accept(ExpressionData $value): ExpressionData
    {
        return match (true) {
            $value->sort->equals($this) => $value,
            $value->sort->equals(self::empty()) => new ExpressionData($this, PhpArraySmt::emptyAs($value->term, $this->value->smtSort()), $value->safe),
            default => $value->requireSort($this),
        };
    }

    /** @inheritDoc */
    public function offsetExists(ExpressionData $container, ExpressionData $offset): string
    {
        return PhpArraySmt::has($container->requireSort($this)->term, self::key($offset));
    }

    /** @inheritDoc */
    public function offsetValue(ExpressionData $container, ExpressionData $offset): ExpressionData
    {
        $array = $container->requireSort($this);

        return new ExpressionData($this->value, PhpArraySmt::get($array->term, self::key($offset)), SmtBuilder::and($array->safe, $offset->safe));
    }

    /**
     * Stores an element of this array's value type, or the first element of the empty array literal.
     *
     * An append is safe unless the next free element is PHP_INT_MAX and already used, where PHP warns.
     *
     * @inheritDoc
     */
    public function writeOffset(ExpressionData $container, ?ExpressionData $offset, ExpressionData $element): ExpressionData
    {
        $type = $this->value instanceof NeverType ? new self($element->sort) : $this;
        $array = $type->accept($container->requireSort($this));
        $stored = $element->convertsTo($type->value)
            ? $element->convertTo($type->value)
            : throw new UnsupportedException("Unsupported element of type {$element->sort->name()} in {$this->name()}.");
        $valueSort = $type->value->smtSort();

        if ($offset === null) {
            $appended = PhpArraySmt::bind([$array->term, $stored->term], static fn (string $a, string $v): string => PhpArraySmt::insert($a, PhpArraySmt::appendKey($a), $v, $valueSort));
            $free = PhpArraySmt::bind([$array->term], static fn (string $a): string => SmtBuilder::not(PhpArraySmt::has($a, PhpArraySmt::appendKey($a))));

            return new ExpressionData($type, $appended, SmtBuilder::and($array->safe, $stored->safe, $free));
        }

        return new ExpressionData($type, PhpArraySmt::put($array->term, self::key($offset), $stored->term, $valueSort), SmtBuilder::and($array->safe, $offset->safe, $stored->safe));
    }

    /** @inheritDoc */
    public function unsetOffset(ExpressionData $container, ExpressionData $offset): ExpressionData
    {
        $array = $container->requireSort($this);

        return new ExpressionData($this, PhpArraySmt::delete($array->term, self::key($offset), $this->value->smtSort()), SmtBuilder::and($array->safe, $offset->safe));
    }

    /**
     * Converts an offset to the key PHP uses.
     *
     * @param ExpressionData $offset Offset value.
     * @return string Key SMT term.
     * @throws UnsupportedException For offsets other than ints, strings and int|string values.
     */
    public static function key(ExpressionData $offset): string
    {
        return match (true) {
            $offset->sort->equals(SortEnum::Int) => PhpArraySmt::intKey($offset->term),
            $offset->sort->equals(new ByteStringType()) => PhpArraySmt::stringKey($offset->term),
            $offset->sort instanceof AbstractIntStringType => $offset->sort->arrayKey($offset->term),
            default => throw new UnsupportedException("Unsupported array key of type {$offset->sort->name()}."),
        };
    }
}
