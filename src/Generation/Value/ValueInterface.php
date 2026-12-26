<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Value;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * One concrete PHP value, independent of how a test writes it.
 */
interface ValueInterface
{
    /**
     * Builds the condition that a symbolic value is this value.
     *
     * @param ExpressionData $symbol Symbolic value of a type admitting this value.
     * @param HeapData|null $heap Object state the symbolic value is observed in; null where none is modelled.
     * @return string Boolean SMT term.
     * @throws UnsupportedException When the symbol's type does not admit the value.
     */
    public function equals(ExpressionData $symbol, ?HeapData $heap = null): string;

    /**
     * Writes the PHP expression that creates the value, valid in every namespace; equal values have equal expressions.
     *
     * @return string PHP expression.
     */
    public function code(): string;
}
