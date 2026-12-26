<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Value;

use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\TypeInterface;

/**
 * A value that needs no object state, so that one term denotes it.
 */
interface TermValueInterface extends ValueInterface
{
    /**
     * Writes the value as a term.
     *
     * @param TypeInterface $type Type to represent it in.
     * @return string|null SMT term of the type's sort, or null when the value is not known precisely enough.
     * @throws UnsupportedException When the type does not admit the value.
     */
    public function term(TypeInterface $type): ?string;
}
