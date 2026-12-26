<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PhpParser\Node;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Contract\Data\ThrowsClauseData;
use PHPVerify\Generation\Data\LiteralsData;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;

/**
 * Collects the literals of a function's contracts and body.
 */
final readonly class LiteralReader
{
    /**
     * @param ContractReader $contracts Reads and parses contract expressions.
     * @param GenerationLimitsPolicy $limits Most literals per type.
     */
    public function __construct(private ContractReader $contracts, private GenerationLimitsPolicy $limits) {}

    /**
     * Reads the literals of a function.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Annotated function declaration.
     * @return LiteralsData Distinct literals, those of the contracts first.
     */
    public function read(Stmt\Function_|Stmt\ClassMethod $function): LiteralsData
    {
        $contracts = $this->contracts->read($function);
        $expressions = [...$contracts->requires, ...$contracts->ensures, ...array_map(static fn (ThrowsClauseData $clause): string => $clause->ensures, $contracts->throws)];
        $nodes = [...array_map($this->contracts->parse(...), $expressions), ...$function->stmts ?? []];
        $finder = new NodeFinder();
        $negated = array_map(static fn (Node\Expr\UnaryMinus $minus): ?int => $minus->expr instanceof Scalar\Int_ ? -$minus->expr->value : null, $finder->findInstanceOf($nodes, Node\Expr\UnaryMinus::class));
        $integers = array_map(static fn (Scalar\Int_ $integer): int => $integer->value, $finder->findInstanceOf($nodes, Scalar\Int_::class));
        $strings = array_map(static fn (Scalar\String_ $string): string => $string->value, $finder->findInstanceOf($nodes, Scalar\String_::class));

        return new LiteralsData(
            array_slice(array_values(array_unique([...$integers, ...array_filter($negated, is_int(...))])), 0, $this->limits->maxLiterals()),
            array_slice(array_values(array_unique($strings)), 0, $this->limits->maxLiterals()),
        );
    }
}
