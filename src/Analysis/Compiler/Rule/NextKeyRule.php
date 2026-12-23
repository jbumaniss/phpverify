<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Type\ArrayType;

/**
 * Compiles the reserved contract function `\PHPVerify\nextKey($array)`: the key `$array[] = ...` would use.
 *
 * It is PHP's next free element, or 0 before any int key was inserted. A list built by appending from `[]` has it
 * equal to its count, which an invariant must state for the list to stay a list, since `unset()` leaves it larger.
 */
class NextKeyRule extends AbstractReservedFunctionRule
{
    /**
     * Builds the append key of an array argument.
     *
     * @param Expr $node Call accepted by supports().
     * @param array<string, ExpressionData> $variables Scope for the argument.
     * @param ExpressionCompiler $compiler Compiler for the argument.
     * @return ExpressionData Integer key.
     * @throws UnsupportedException When the argument is not an array.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        $argument = $node instanceof Expr\FuncCall && $node->args[0] instanceof Arg ? $node->args[0]->value : throw new \LogicException('Expected a call.');
        $array = $compiler->compile($argument, $variables);

        return $array->sort instanceof ArrayType
            ? new ExpressionData(SortEnum::Int, PhpArraySmt::appendInteger($array->term), $array->safe)
            : throw new UnsupportedException("Unsupported argument of type {$array->sort->name()} to \\{$this->functionName()}().");
    }

    /** @inheritDoc */
    protected function functionName(): string
    {
        return 'PHPVerify\nextKey';
    }

    /** @inheritDoc */
    protected function arity(): int
    {
        return 1;
    }
}
