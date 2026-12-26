<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\EnumModelData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Type of the cases of one enum declared in the analysed source.
 *
 * A value is the position of a case in declaration order, so the domain is finite and a `match` over every case is
 * exhaustive. PHP code never sees the position: a case is not an integer, an object with state, or a case of
 * another enum.
 */
final readonly class EnumType implements TypeInterface, IdentityComparableInterface
{
    /**
     * @param EnumModelData $model Cases of the enum.
     */
    public function __construct(public EnumModelData $model) {}

    /**
     * Returns the enum type of a value's type, looking through a nullable type.
     *
     * @param TypeInterface $type Value type.
     * @return EnumType|null Enum type, or null for values that are not enum cases.
     */
    public static function of(TypeInterface $type): ?self
    {
        $inner = $type instanceof NullableType ? $type->inner : $type;

        return $inner instanceof self ? $inner : null;
    }

    /**
     * Returns the value of a case.
     *
     * @param string $name Case name.
     * @return ExpressionData|null Case value, or null when the enum has no such case.
     */
    public function case(string $name): ?ExpressionData
    {
        $position = $this->model->position($name);

        return $position === null ? null : new ExpressionData($this, SmtBuilder::integer($position));
    }

    /** @inheritDoc */
    public function name(): string
    {
        return $this->model->name;
    }

    /** @inheritDoc */
    public function smtSort(): string
    {
        return 'Int';
    }

    /** @inheritDoc */
    public function equals(TypeInterface $other): bool
    {
        return $other instanceof self && $other->model->key === $this->model->key;
    }

    /** @inheritDoc */
    public function domain(string $term, IntegerSemanticsInterface $integers): string
    {
        return SmtBuilder::and(
            SmtBuilder::apply('<=', '0', $term),
            SmtBuilder::apply('<', $term, SmtBuilder::integer(count($this->model->cases))),
        );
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

    /** @inheritDoc */
    public function falsy(string $term): string
    {
        return SmtBuilder::false();
    }

    /**
     * PHP cannot convert a case to a string, not even one of a string-backed enum.
     *
     * @inheritDoc
     */
    public function stringValue(string $term): string
    {
        throw new UnsupportedException("Unsupported conversion of {$this->name()} to string.");
    }

    /** @inheritDoc */
    public function identical(string $left, string $right): string
    {
        return SmtBuilder::apply('=', $left, $right);
    }

    /**
     * A case is never identical to a value that is null or a case of another enum.
     *
     * @inheritDoc
     */
    public function identicalTo(string $term, ExpressionData $other): ?string
    {
        $enum = self::of($other->sort);

        return $enum === null || $enum->equals($this) ? null : SmtBuilder::false();
    }

    /** @inheritDoc */
    public function accept(ExpressionData $value): ExpressionData
    {
        return $value->requireSort($this);
    }
}
