<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Type of the single value `null`, represented by the Boolean true.
 */
final readonly class NullType implements TypeInterface
{
    /**
     * Returns the value `null`.
     *
     * @return ExpressionData Null value.
     */
    public static function value(): ExpressionData
    {
        return new ExpressionData(new self(), SmtBuilder::true());
    }

    /** @inheritDoc */
    public function name(): string
    {
        return 'null';
    }

    /** @inheritDoc */
    public function smtSort(): string
    {
        return 'Bool';
    }

    /** @inheritDoc */
    public function equals(TypeInterface $other): bool
    {
        return $other instanceof self;
    }

    /** @inheritDoc */
    public function domain(string $term, IntegerSemanticsInterface $integers): string
    {
        return SmtBuilder::apply('=', $term, SmtBuilder::true());
    }

    /** @inheritDoc */
    public function nullness(string $term): string
    {
        return SmtBuilder::true();
    }

    /** @inheritDoc */
    public function withoutNull(ExpressionData $value): ?ExpressionData
    {
        return null;
    }

    /** @inheritDoc */
    public function falsy(string $term): string
    {
        return SmtBuilder::true();
    }

    /** @inheritDoc */
    public function stringValue(string $term): string
    {
        return SmtBuilder::string('');
    }

    /** @inheritDoc */
    public function identical(string $left, string $right): string
    {
        return SmtBuilder::true();
    }

    /** @inheritDoc */
    public function accept(ExpressionData $value): ExpressionData
    {
        return $value->sort->equals($this) ? $value : throw new UnsupportedException("Expected null, got {$value->sort->name()}.");
    }
}
