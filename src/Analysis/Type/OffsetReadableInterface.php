<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Optional capability of a type whose values PHP reads with `$value[$offset]`, such as strings.
 */
interface OffsetReadableInterface
{
    /**
     * Reads the element at an offset.
     *
     * @param ExpressionData $container Value of this type.
     * @param ExpressionData $offset Offset value.
     * @param ExpressionCompiler $compiler Compiler providing the shared semantics.
     * @return ExpressionData Element, safe only where PHP reads it without a warning or error.
     * @throws UnsupportedException When the offset's type is not supported.
     */
    public function readOffset(ExpressionData $container, ExpressionData $offset, ExpressionCompiler $compiler): ExpressionData;
}
