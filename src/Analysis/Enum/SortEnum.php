<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Enum;

/**
 * Value domain of a symbolic expression.
 */
enum SortEnum: string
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
}
