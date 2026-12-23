<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Enum;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\TypeInterface;

/**
 * Scalar value domain of a symbolic expression.
 */
enum SortEnum: string implements TypeInterface
{
    case Int = 'Int';
    case Bool = 'Bool';

    /**
     * Returns the SMT-LIB sort name used when declaring solver constants.
     *
     * @return string SMT-LIB sort identifier.
     */
    public function smtName(): string
    {
        return $this->value;
    }

    /** @inheritDoc */
    public function name(): string
    {
        return $this->value;
    }

    /** @inheritDoc */
    public function smtSort(): string
    {
        return $this->smtName();
    }

    /** @inheritDoc */
    public function equals(TypeInterface $other): bool
    {
        return $other === $this;
    }

    /** @inheritDoc */
    public function domain(string $term, IntegerSemanticsInterface $integers): string
    {
        return $integers->domain($this, $term);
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
        return match ($this) {
            self::Int => SmtBuilder::apply('=', $term, SmtBuilder::integer(0)),
            self::Bool => SmtBuilder::not($term),
        };
    }

    /**
     * Converts an int to its decimal digits with a leading minus sign when negative, and a bool to "1" or "".
     *
     * @inheritDoc
     */
    public function stringValue(string $term): string
    {
        return match ($this) {
            self::Int => SmtBuilder::apply(
                'ite',
                SmtBuilder::apply('>=', $term, '0'),
                SmtBuilder::apply('str.from_int', $term),
                SmtBuilder::apply('str.++', SmtBuilder::string('-'), SmtBuilder::apply('str.from_int', SmtBuilder::apply('-', $term))),
            ),
            self::Bool => SmtBuilder::apply('ite', $term, SmtBuilder::string('1'), SmtBuilder::string('')),
        };
    }

    /** @inheritDoc */
    public function identical(string $left, string $right): string
    {
        return SmtBuilder::apply('=', $left, $right);
    }

    /** @inheritDoc */
    public function accept(ExpressionData $value): ExpressionData
    {
        return $value->requireSort($this);
    }
}
