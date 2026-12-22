<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * min() or max() of two or more ints; the result is one of the arguments, so it needs no range check.
 */
final class MinMaxFunction implements BuiltinFunctionInterface
{
    /**
     * @param string $name 'min' or 'max'.
     * @throws \InvalidArgumentException For any other name.
     */
    public function __construct(private readonly string $name)
    {
        if ($name !== 'min' && $name !== 'max') {
            throw new \InvalidArgumentException("Unsupported function: {$name}.");
        }
    }

    /** @inheritDoc */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * Accepts two or more arguments; a single argument must be an array in PHP.
     *
     * @param int $arguments Number of arguments.
     * @return bool True for at least two arguments.
     */
    public function accepts(int $arguments): bool
    {
        return $arguments >= 2;
    }

    /**
     * Selects the first argument that is not exceeded (min) or not undercut (max) by any later one.
     *
     * Each argument term occurs a bounded number of times, so the result grows quadratically, not exponentially.
     *
     * @inheritDoc
     * @throws UnsupportedException When an argument is not an int.
     */
    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        $terms = array_map(static fn (ExpressionData $argument): string => $argument->requireSort(SortEnum::Int)->term, $arguments);
        $comparison = $this->name === 'min' ? '<=' : '>=';
        $selected = $terms[count($terms) - 1];
        for ($index = count($terms) - 2; $index >= 0; --$index) {
            $bounds = array_map(
                static fn (string $later): string => SmtBuilder::apply($comparison, $terms[$index], $later),
                array_slice($terms, $index + 1),
            );
            $selected = SmtBuilder::apply('ite', SmtBuilder::and(...$bounds), $terms[$index], $selected);
        }

        return new ExpressionData(SortEnum::Int, $selected, SmtBuilder::and(...array_map(static fn (ExpressionData $argument): string => $argument->safe, $arguments)));
    }
}
