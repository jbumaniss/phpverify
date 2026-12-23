<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\Rule\IntegerDivisionRule;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;

/**
 * intdiv(): the quotient rounded toward zero; a zero divisor and an unrepresentable quotient are unsafe.
 */
final class IntdivFunction implements BuiltinFunctionInterface
{
    /** @inheritDoc */
    public function name(): string
    {
        return 'intdiv';
    }

    /** @inheritDoc */
    public function accepts(int $arguments): bool
    {
        return $arguments === 2;
    }

    /** @inheritDoc */
    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        [$dividend, $divisor] = array_map(static fn (ExpressionData $argument): ExpressionData => $argument->requireSort(SortEnum::Int), $arguments);

        return $compiler->integers()->arithmetic(
            IntegerDivisionRule::quotient($dividend->term, $divisor->term),
            IntegerDivisionRule::divisionSafety($dividend, $divisor),
        );
    }
}
