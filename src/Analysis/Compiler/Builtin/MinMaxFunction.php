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
     * Folds the arguments left to right, keeping the smaller (min) or larger (max) value so far.
     *
     * Every argument is bound once by a let, so the term grows linearly with the arguments. Equal ints are
     * indistinguishable, so which of them PHP returns does not matter.
     *
     * @inheritDoc
     * @throws UnsupportedException When an argument is not an int.
     */
    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        $terms = array_map(static fn (ExpressionData $argument): string => $argument->requireSort(SortEnum::Int)->term, $arguments);
        $selected = self::unusedName('s!', $terms);
        $next = self::unusedName('a!', $terms);
        $kept = SmtBuilder::apply('ite', SmtBuilder::apply($this->name === 'min' ? '<=' : '>=', $selected, $next), $selected, $next);
        $body = $selected;
        for ($index = count($terms) - 1; $index > 0; --$index) {
            $body = SmtBuilder::let($next, $terms[$index], SmtBuilder::let($selected, $kept, $body));
        }

        return new ExpressionData(
            SortEnum::Int,
            SmtBuilder::let($selected, $terms[0], $body),
            SmtBuilder::and(...array_map(static fn (ExpressionData $argument): string => $argument->safe, $arguments)),
        );
    }

    /**
     * Returns a symbol that occurs in none of the terms, so binding it captures none of their symbols.
     *
     * @param string $stem Symbol prefix.
     * @param list<string> $terms Argument terms.
     * @return string Stem followed by the first number not found in any term.
     */
    private static function unusedName(string $stem, array $terms): string
    {
        $text = implode(' ', $terms);
        $number = 0;
        while (str_contains($text, $stem . $number)) {
            ++$number;
        }

        return $stem . $number;
    }
}
