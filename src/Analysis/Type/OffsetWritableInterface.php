<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Optional capability of a type whose values PHP changes with `$value[$offset] = ...`, `$value[] = ...` and unset().
 */
interface OffsetWritableInterface
{
    /**
     * Sets the element at an offset, or appends it when the offset is null.
     *
     * @param ExpressionData $container Value of this type.
     * @param ExpressionData|null $offset Offset value; null for `$value[] = ...`.
     * @param ExpressionData $element Element to store.
     * @return ExpressionData New container, whose type may differ, safe where PHP stores the element without a warning.
     * @throws UnsupportedException When the offset or element is not supported.
     */
    public function writeOffset(ExpressionData $container, ?ExpressionData $offset, ExpressionData $element): ExpressionData;

    /**
     * Removes the element at an offset if it exists.
     *
     * @param ExpressionData $container Value of this type.
     * @param ExpressionData $offset Offset value.
     * @return ExpressionData New container of this type.
     * @throws UnsupportedException When the offset is not supported.
     */
    public function unsetOffset(ExpressionData $container, ExpressionData $offset): ExpressionData;
}
