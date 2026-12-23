<?php

declare(strict_types=1);

namespace PHPVerify\Contract\Data;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\TypeInterface;

/**
 * Symbolic model of a function signature.
 */
final readonly class SignatureData
{
    /**
     * @param array<string, ExpressionData> $parameters Parameter name mapped to its symbolic value.
     * @param array<string, string> $symbols Solver constant mapped to its SMT sort.
     * @param list<string> $domain SMT constraints implied by the parameter types.
     * @param TypeInterface $returnSort Declared return type.
     * @param array<string, DeclaredTypeData> $declarations Declared type of each parameter, whose refinements belong to the precondition.
     */
    public function __construct(
        public array $parameters,
        public array $symbols,
        public array $domain,
        public TypeInterface $returnSort,
        public array $declarations = [],
    ) {}

    /**
     * Builds the condition the parameter declarations' refinements, such as `list<int>`, impose on argument values.
     *
     * The function assumes it for its parameters and callers must establish it for their arguments.
     *
     * @param array<string, ExpressionData> $arguments Value of each parameter.
     * @return string Boolean SMT term.
     */
    public function refinement(array $arguments): string
    {
        $conditions = [];
        foreach ($this->declarations as $name => $declaration) {
            $conditions[] = $declaration->constraint($arguments[$name]->term);
        }

        return SmtBuilder::and(...$conditions);
    }
}
