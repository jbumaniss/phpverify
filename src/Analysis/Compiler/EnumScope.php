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

    private ?string $self = null;

    /**
     * Starts a new analysis.
     *
     * @param EnumModelsInterface|null $enums Enums of the analysed source; null when it is not known.
     * @param string|null $self Lower-case fully qualified name of the class or enum whose code is analysed, which `self` denotes.
     */
    public function begin(?EnumModelsInterface $enums, ?string $self = null): void
    {
        $this->enums = $enums;
        $this->self = $self;
    }

    /**
     * Returns the enum a name certainly denotes. Enums are final, so `static` is `self` in their code.
     *
     * @param Name $name Class name in an expression.
     * @return EnumType|null Enum type, or null when the name is not fully qualified or relative, or not an enum of the source.
     */
    public function named(Name $name): ?EnumType
    {
        $key = match (true) {
            $name instanceof Name\FullyQualified => $name->toLowerString(),
            in_array($name->toLowerString(), ['self', 'static'], true) => $this->self,
            default => null,
        };

        return $key === null ? null : $this->enums?->find($key);
    }
}
