<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Type without values: the element type of the empty array literal, before any element is stored.
 *
 * Its SMT sort is a placeholder, since no value of the type is ever built or read.
 */
final readonly class NeverType implements TypeInterface
{
    /** @inheritDoc */
    public function name(): string
    {
        return 'never';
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
        return SmtBuilder::false();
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
        return $value->requireSort($this);
    }
}
