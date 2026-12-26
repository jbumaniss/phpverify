<?php

declare(strict_types=1);

namespace PHPVerify\Contract\Data;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Type\VoidType;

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
     * @param DeclaredTypeData|null $returnDeclaration Declared return type, whose refinements belong to the postcondition; null declares none.
     * @param array<string, Expr> $defaults Default value of each parameter that declares one.
     */
    public function __construct(
        public array $parameters,
        public array $symbols,
        public array $domain,
        public TypeInterface $returnSort,
        public array $declarations = [],
        public ?DeclaredTypeData $returnDeclaration = null,
        public array $defaults = [],
    ) {}

    /**
     * Returns the variables a postcondition may read: those given and the result, unless the function returns none.
     *
     * @param array<string, ExpressionData> $variables Parameters, and `this` where visible.
     * @param string $name Name of the result variable.
     * @param ExpressionData $result Returned value.
     * @return array<string, ExpressionData> Scope of the postconditions.
     */
    public function withResult(array $variables, string $name, ExpressionData $result): array
    {
        return $this->returnSort instanceof VoidType ? $variables : [...$variables, $name => $result];
    }

    /**
     * Builds the condition the return declaration's refinements, such as `@return list<int>`, impose on a result.
     *
     * The function must establish it on every return and callers assume it.
     *
     * @param string $result SMT term of the result.
     * @return string Boolean SMT term.
     */
    public function returnRefinement(string $result): string
    {
        return $this->returnDeclaration?->constraint($result) ?? SmtBuilder::true();
    }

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
