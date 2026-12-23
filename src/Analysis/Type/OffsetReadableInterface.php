<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Optional capability of a type whose values PHP reads with `$value[$offset]`, such as strings and arrays.
 *
 * A read is safe where the offset exists; isset(), empty() and ?? test existence instead of requiring it.
 */
interface OffsetReadableInterface
{
    /**
     * Builds the condition that an offset exists, so that PHP reads it without a warning.
     *
     * @param ExpressionData $container Value of this type.
     * @param ExpressionData $offset Offset value.
     * @return string Boolean SMT term.
     * @throws UnsupportedException When the offset's type is not supported.
     */
    public function offsetExists(ExpressionData $container, ExpressionData $offset): string;

    /**
     * Returns the element at an offset, meaningful where the offset exists.
     *
     * @param ExpressionData $container Value of this type.
     * @param ExpressionData $offset Offset value.
     * @return ExpressionData Element whose safety condition is that of the operands, without the offset's existence.
     * @throws UnsupportedException When the offset's type is not supported.
     */
    public function offsetValue(ExpressionData $container, ExpressionData $offset): ExpressionData;
}
