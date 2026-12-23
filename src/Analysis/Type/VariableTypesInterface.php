<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Supplies the types a statement's doc comment declares for variables, such as `@var list<int> $items`.
 */
interface VariableTypesInterface
{
    /**
     * Returns the declared types of variables.
     *
     * @param string|null $doc Doc comment text; null without one.
     * @return array<string, TypeInterface> Variable name without the dollar sign mapped to its declared type.
     * @throws UnsupportedException When a declared type is not supported.
     */
    public function variableTypes(?string $doc): array;
}
