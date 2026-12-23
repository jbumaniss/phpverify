<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

/**
 * Declares no variable types: doc comments of statements are ignored.
 */
final readonly class UndeclaredVariableTypes implements VariableTypesInterface
{
    /** @inheritDoc */
    public function variableTypes(?string $doc): array
    {
        return [];
    }
}
