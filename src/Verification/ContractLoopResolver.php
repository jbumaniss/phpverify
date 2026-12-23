<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Loop\LoopContractResolverInterface;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Contract\Data\LoopContractsData;
use PHPVerify\Contract\LoopContractReader;
use PHPVerify\Contract\Policy\SymbolNamingPolicy;

/**
 * Compiles the loop annotations of one function body with the contract compiler and names the constants of loop iterations.
 */
final class ContractLoopResolver implements LoopContractResolverInterface
{
    /** @var array<string, string> */
    private array $symbols = [];

    /** @var array<int, LoopContractsData> */
    private array $contracts = [];

    /**
     * @param LoopContractReader $reader Reader of loop annotations.
     * @param SymbolNamingPolicy $naming Owner of solver constant names.
     * @param \Closure(list<string>, array<string, ExpressionData>): ExpressionData $clauses Compiles the conjunction of contract expressions in a scope.
     * @param \Closure(string, array<string, ExpressionData>): ExpressionData $expression Compiles one contract expression in a scope.
     */
    public function __construct(
        private readonly LoopContractReader $reader,
        private readonly SymbolNamingPolicy $naming,
        private readonly \Closure $clauses,
        private readonly \Closure $expression,
    ) {}

    /** @inheritDoc */
    public function invariant(Stmt $loop, array $variables): ExpressionData
    {
        return ($this->clauses)($this->contractsOf($loop)->invariants, $variables);
    }

    /** @inheritDoc */
    public function hasVariant(Stmt $loop): bool
    {
        return $this->contractsOf($loop)->variant !== null;
    }

    /** @inheritDoc */
    public function variant(Stmt $loop, array $variables): ExpressionData
    {
        $variant = $this->contractsOf($loop)->variant ?? throw new \LogicException('The loop declares no measure.');

        return ($this->expression)($variant, $variables)->requireSort(SortEnum::Int);
    }

    /** @inheritDoc */
    public function fresh(string $variable, TypeInterface $sort): string
    {
        $symbol = $this->naming->loopSymbol(count($this->symbols) + 1, $variable);
        $this->symbols[$symbol] = $sort->smtSort();

        return $symbol;
    }

    /**
     * Returns the solver constants introduced for loop iterations so far.
     *
     * @return array<string, string> Constant name mapped to its SMT sort.
     */
    public function symbols(): array
    {
        return $this->symbols;
    }

    /**
     * Tells whether some loop has been abstracted by its annotations.
     *
     * @return bool True once the annotations of a loop have been read.
     */
    public function hasAbstracted(): bool
    {
        return $this->contracts !== [];
    }

    /**
     * Reads a loop's annotations once.
     *
     * @param Stmt $loop Loop statement.
     * @return LoopContractsData Annotations of the loop.
     */
    private function contractsOf(Stmt $loop): LoopContractsData
    {
        return $this->contracts[spl_object_id($loop)] ??= $this->reader->read($loop);
    }
}
