<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * The enums of the analysed source whose cases are known.
 */
interface EnumModelsInterface
{
    /**
     * Returns the type of an enum's cases.
     *
     * @param string $key Lower-case fully qualified name.
     * @return EnumType|null Enum type, or null when the source declares no enum of that name.
     * @throws UnsupportedException When the enum is declared more than once or its declaration is not supported.
     */
    public function find(string $key): ?EnumType;
}
