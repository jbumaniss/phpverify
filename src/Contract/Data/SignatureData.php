<?php

declare(strict_types=1);

namespace PHPVerify\Contract\Data;

use PHPVerify\Analysis\Data\ExpressionData;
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
     */
    public function __construct(
        public array $parameters,
        public array $symbols,
        public array $domain,
        public TypeInterface $returnSort,
    ) {}
}
