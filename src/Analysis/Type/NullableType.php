<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Type admitting `null` and every value of an inner type, such as `?int`.
 */
final readonly class NullableType implements TypeInterface
{
    /**
     * @param TypeInterface $inner Type of the non-null values; neither null nor nullable.
     * @throws UnsupportedException When the inner type already admits null.
     */
    public function __construct(public TypeInterface $inner)
    {
        if ($inner instanceof self || $inner instanceof NullType) {
            throw new UnsupportedException("Unsupported nullable type of {$inner->name()}.");
        }
    }

    /** @inheritDoc */
    public function name(): string
    {
        return '?' . $this->inner->name();
    }

    /** @inheritDoc */
    public function smtSort(): string
    {
        return SmtBuilder::nullableSort($this->inner->smtSort());
    }

    /** @inheritDoc */
    public function equals(TypeInterface $other): bool
    {
        return $other instanceof self && $this->inner->equals($other->inner);
    }

    /** @inheritDoc */
    public function domain(string $term, IntegerSemanticsInterface $integers): string
    {
        return SmtBuilder::or(SmtBuilder::isNull($term, $this->smtSort()), $this->inner->domain(SmtBuilder::nonNull($term), $integers));
    }

    /** @inheritDoc */
    public function nullness(string $term): string
    {
        return SmtBuilder::isNull($term, $this->smtSort());
    }

    /** @inheritDoc */
    public function withoutNull(ExpressionData $value): ExpressionData
    {
        return new ExpressionData($this->inner, SmtBuilder::nonNull($value->requireSort($this)->term), $value->safe);
    }

    /** @inheritDoc */
    public function falsy(string $term): string
    {
        return SmtBuilder::or($this->nullness($term), $this->inner->falsy(SmtBuilder::nonNull($term)));
    }

    /** @inheritDoc */
    public function stringValue(string $term): string
    {
        return SmtBuilder::apply('ite', $this->nullness($term), SmtBuilder::string(''), $this->inner->stringValue(SmtBuilder::nonNull($term)));
    }

    /**
     * Two nullable values are identical when both are null, or both are not and their inner values are identical.
     *
     * @inheritDoc
     */
    public function identical(string $left, string $right): string
    {
        return PhpArraySmt::bind([$left, $right], fn (string $l, string $r): string => SmtBuilder::or(
            SmtBuilder::and($this->nullness($l), $this->nullness($r)),
            SmtBuilder::and(
                SmtBuilder::not($this->nullness($l)),
                SmtBuilder::not($this->nullness($r)),
                $this->inner->identical(SmtBuilder::nonNull($l), SmtBuilder::nonNull($r)),
            ),
        ));
    }

    /**
     * Converts null, a value of this type or a value the inner type accepts.
     *
     * @param ExpressionData $value Value to convert.
     * @return ExpressionData Nullable value with the same safety condition.
     * @throws UnsupportedException When the inner type does not accept the value.
     */
    public function accept(ExpressionData $value): ExpressionData
    {
        return match (true) {
            $value->sort->equals($this) => $value,
            $value->sort instanceof NullType => new ExpressionData($this, SmtBuilder::null($this->smtSort()), $value->safe),
            default => $this->some($this->inner->accept($value)),
        };
    }

    /**
     * Builds the condition that a value of this type is null.
     *
     * @param ExpressionData $value Value of this type.
     * @return string Boolean SMT term.
     */
    public function isNull(ExpressionData $value): string
    {
        return $this->nullness($value->requireSort($this)->term);
    }

    /**
     * Returns the inner value of a value of this type, safe only where it is not null.
     *
     * @param ExpressionData $value Value of this type.
     * @return ExpressionData Inner value whose safety requires it to be non-null.
     */
    public function unwrap(ExpressionData $value): ExpressionData
    {
        return $this->withoutNull($value)->withSafety(SmtBuilder::not($this->isNull($value)));
    }

    /**
     * Wraps a value of the inner type.
     *
     * @param ExpressionData $value Value of the inner type.
     * @return ExpressionData Non-null value of this type.
     */
    private function some(ExpressionData $value): ExpressionData
    {
        return new ExpressionData($this, SmtBuilder::some($value->term, $this->smtSort()), $value->safe);
    }
}
