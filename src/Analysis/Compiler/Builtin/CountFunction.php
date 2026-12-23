<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\PhpArraySmt;

/**
 * count() of an array: its number of entries; COUNT_RECURSIVE is not supported.
 */
final class CountFunction implements BuiltinFunctionInterface
{
    use ArrayArgumentTrait;

    /** @inheritDoc */
    public function name(): string
    {
        return 'count';
    }

    /** @inheritDoc */
    public function accepts(int $arguments): bool
    {
        return $arguments === 1;
    }

    /** @inheritDoc */
    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        $array = self::array($arguments[0], $this->name());

        return new ExpressionData(SortEnum::Int, PhpArraySmt::count($array->term), $array->safe);
    }
}
