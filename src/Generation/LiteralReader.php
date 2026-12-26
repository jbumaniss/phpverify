<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PhpParser\Node;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\EnumModelsInterface;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Contract\Data\ThrowsClauseData;
use PHPVerify\Generation\Data\LiteralsData;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;

/**
 * Collects the literals of a function's contracts and body, and the backing values of enums it converts values to.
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
     * @param EnumModelsInterface|null $enums Enums of the source, or null.
     * @return LiteralsData Distinct literals, those of the contracts first.
     */
    public function read(Stmt\Function_|Stmt\ClassMethod $function, ?EnumModelsInterface $enums = null): LiteralsData
    {
        $contracts = $this->contracts->read($function);
        $expressions = [...$contracts->requires, ...$contracts->ensures, ...array_map(static fn (ThrowsClauseData $clause): string => $clause->ensures, $contracts->throws)];
        $nodes = [...array_map($this->contracts->parse(...), $expressions), ...$function->stmts ?? []];
        $finder = new NodeFinder();
        $negated = array_map(static fn (Node\Expr\UnaryMinus $minus): ?int => $minus->expr instanceof Scalar\Int_ ? -$minus->expr->value : null, $finder->findInstanceOf($nodes, Node\Expr\UnaryMinus::class));
        $integers = array_map(static fn (Scalar\Int_ $integer): int => $integer->value, $finder->findInstanceOf($nodes, Scalar\Int_::class));
        $strings = array_map(static fn (Scalar\String_ $string): string => $string->value, $finder->findInstanceOf($nodes, Scalar\String_::class));
        $backing = $enums === null ? [] : $this->backingValues($finder->findInstanceOf($nodes, Node\Expr\StaticCall::class), $function, $enums);

        return new LiteralsData(
            array_slice(array_values(array_unique([...$integers, ...array_filter([...$negated, ...$backing], is_int(...))])), 0, $this->limits->maxLiterals()),
            array_slice(array_values(array_unique([...$strings, ...array_filter($backing, is_string(...))])), 0, $this->limits->maxLiterals()),
        );
    }

    /**
     * Lists the backing values of the enums whose static methods are called.
     *
     * @param list<Node\Expr\StaticCall> $calls Static calls of the function.
     * @param Stmt\Function_|Stmt\ClassMethod $function Function, whose enum `self` denotes.
     * @param EnumModelsInterface $enums Enums of the source.
     * @return list<int|string> Backing values.
     */
    private function backingValues(array $calls, Stmt\Function_|Stmt\ClassMethod $function, EnumModelsInterface $enums): array
    {
        $values = [];
        foreach ($calls as $call) {
            try {
                $enum = match (true) {
                    !$call->class instanceof Node\Name => null,
                    in_array($call->class->toLowerString(), ['self', 'static'], true) => $function instanceof Stmt\ClassMethod ? $enums->declaring($function) : null,
                    default => $enums->find($call->class->toLowerString()),
                };
            } catch (UnsupportedException) {
                $enum = null;
            }
            array_push($values, ...array_filter(array_values($enum?->model->cases ?? []), static fn (int|string|null $value): bool => $value !== null));
        }

        return $values;
    }
}
