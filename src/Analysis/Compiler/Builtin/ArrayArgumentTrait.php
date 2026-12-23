<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\ArrayType;

/**
 * Requires a built-in function's argument to be an array, as PHP's array functions do.
 */
trait ArrayArgumentTrait
{
    /**
     * Returns the argument if it is an array.
     *
     * @param ExpressionData $argument Argument value.
     * @param string $function Function name for messages.
     * @return ExpressionData The argument.
     * @throws UnsupportedException For other types.
     */
    private static function array(ExpressionData $argument, string $function): ExpressionData
    {
        return $argument->sort instanceof ArrayType
            ? $argument
            : throw new UnsupportedException("Unsupported argument of type {$argument->sort->name()} to {$function}().");
    }
}
