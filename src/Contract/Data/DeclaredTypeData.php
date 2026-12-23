<?php

declare(strict_types=1);

namespace PHPVerify\Contract\Data;

use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\TypeInterface;

/**
 * A declared type: the symbolic type of its values and refinements the declaration adds, such as `list<int>`.
 *
 * Refinements are not part of the type, because operations on values can break them; a parameter's refinements
 * belong to the function's precondition.
 */
final readonly class DeclaredTypeData
{
    /**
     * @param TypeInterface $type Type of the declared values.
     * @param list<\Closure(string): string> $refinements Conditions on a value's SMT term.
     */
    public function __construct(public TypeInterface $type, public array $refinements = []) {}

    /**
     * Builds the condition the declaration's refinements impose on a value.
     *
     * @param string $term SMT term of the value.
     * @return string Boolean SMT term; true without refinements.
     */
    public function constraint(string $term): string
    {
        return SmtBuilder::and(...array_map(static fn (\Closure $refinement): string => $refinement($term), $this->refinements));
    }
}
