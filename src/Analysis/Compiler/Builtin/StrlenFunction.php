<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Type\ByteStringType;

/**
 * strlen() of a string: its number of bytes.
 *
 * Every PHP string is shorter than PHP_INT_MAX bytes, since memory limits fail allocation long before, so the
 * length is an int without a safety condition of its own.
 */
final class StrlenFunction implements BuiltinFunctionInterface
{
    /** @inheritDoc */
    public function name(): string
    {
        return 'strlen';
    }

    /** @inheritDoc */
    public function accepts(int $arguments): bool
    {
        return $arguments === 1;
    }

    /** @inheritDoc */
    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        $string = $arguments[0]->requireSort(new ByteStringType());

        return new ExpressionData(SortEnum::Int, ByteStringType::length($string->term), $string->safe);
    }
}
