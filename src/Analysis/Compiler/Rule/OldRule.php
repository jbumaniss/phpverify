<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Compiles `\PHPVerify\old(expression)`: the expression's value in the object state at the start of the contract's
 * function. Parameters already denote their values at entry, so only object state differs.
 */
class OldRule extends AbstractReservedFunctionRule
{
    /**
     * Compiles the argument against the entry heap of the current heap.
     *
     * @param Expr $node Reserved function call.
     * @param array<string, ExpressionData> $variables Variables visible to the contract.
     * @param ExpressionCompiler $compiler Compiler providing the heap.
     * @return ExpressionData Value at entry.
     * @throws UnsupportedException Where no object state is available.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        assert($node instanceof Expr\FuncCall && $node->args[0] instanceof Arg);
        $heaps = $compiler->heaps();
        $current = $heaps->current() ?? throw new UnsupportedException("\\{$this->functionName()}() needs object state.");

        return $heaps->within($current->entry(), static fn (): ExpressionData => $compiler->compile($node->args[0]->value, $variables), $heaps->path());
    }

    /** @inheritDoc */
    protected function functionName(): string
    {
        return 'PHPVerify\old';
    }

    /** @inheritDoc */
    protected function arity(): int
    {
        return 1;
    }
}
