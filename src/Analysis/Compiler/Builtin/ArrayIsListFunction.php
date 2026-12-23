<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\PhpArraySmt;

/**
 * array_is_list(): whether an array's keys are 0, 1, ... in order.
 */
final class ArrayIsListFunction implements BuiltinFunctionInterface
{
    use ArrayArgumentTrait;

    /** @inheritDoc */
    public function name(): string
    {
        return 'array_is_list';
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

        return new ExpressionData(SortEnum::Bool, PhpArraySmt::isList($array->term), $array->safe);
    }
}
