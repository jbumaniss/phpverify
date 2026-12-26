<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler;

use PhpParser\Node\Name;
use PHPVerify\Analysis\Type\EnumModelsInterface;
use PHPVerify\Analysis\Type\EnumType;

/**
 * The enums one analysis may name, shared by the program and contract compilers.
 */
final class EnumScope
{
    private ?EnumModelsInterface $enums = null;

    /**
     * Starts a new analysis.
     *
     * @param EnumModelsInterface|null $enums Enums of the analysed source; null when it is not known.
     */
    public function begin(?EnumModelsInterface $enums): void
    {
        $this->enums = $enums;
    }

    /**
     * Returns the enum a name certainly denotes.
     *
     * @param Name $name Class name in an expression.
     * @param string|null $self Lower-case name of the class whose code is analysed, which `self` denotes.
     * @return EnumType|null Enum type, or null when the name is relative, not fully qualified or not an enum of the source.
     */
    public function named(Name $name, ?string $self): ?EnumType
    {
        $key = match (true) {
            $name instanceof Name\FullyQualified => $name->toLowerString(),
            $name->toLowerString() === 'self' => $self,
            default => null,
        };

        return $key === null ? null : $this->enums?->find($key);
    }
}
