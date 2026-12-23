<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Enum;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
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
    public function accept(ExpressionData $value): ExpressionData
    {
        return $value->requireSort($this);
    }
}
