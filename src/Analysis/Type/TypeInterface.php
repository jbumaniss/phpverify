<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;

/**
 * Type of a symbolic value: its SMT representation, the values it admits and the values it accepts by conversion.
 */
interface TypeInterface
{
    /**
     * Returns the human-readable type name used in messages.
     *
     * @return string Type name.
     */
    public function name(): string;

    /**
     * Returns the SMT-LIB sort of values of this type.
     *
     * @return string SMT-LIB sort expression.
     */
    public function smtSort(): string;

    /**
     * Tells whether another type denotes the same values with the same representation.
     *
     * @param TypeInterface $other Type to compare.
     * @return bool True for the same type.
     */
    public function equals(TypeInterface $other): bool;

    /**
     * Builds the constraint every value of this type satisfies, such as a parameter or an iteration constant.
     *
     * @param string $term SMT term of the value.
     * @param IntegerSemanticsInterface $integers Integer semantics, the single authority for integer ranges.
     * @return string Boolean SMT term.
     */
    public function domain(string $term, IntegerSemanticsInterface $integers): string;

    /**
     * Builds the condition that a value of this type is null.
     *
     * @param string $term SMT term of the value.
     * @return string Boolean SMT term; false for types without null.
     */
    public function nullness(string $term): string;

    /**
     * Returns a value of this type as a value of its non-null part, meaningful where the value is not null.
     *
     * @param ExpressionData $value Value of this type.
     * @return ExpressionData|null Value of the non-null type with the same safety; null when the type admits only null.
     */
    public function withoutNull(ExpressionData $value): ?ExpressionData;

    /**
     * Builds the condition that a value of this type is falsy in PHP, as `empty()` and `!` test.
     *
     * @param string $term SMT term of the value.
     * @return string Boolean SMT term.
     */
    public function falsy(string $term): string;

    /**
     * Builds PHP's conversion of a value of this type to a byte string, as concatenation applies it.
     *
     * @param string $term SMT term of the value.
     * @return string SMT string term.
     * @throws UnsupportedException When PHP's conversion is not supported, as for arrays.
     */
    public function stringValue(string $term): string;

    /**
     * Builds PHP's identity (`===`) of two values of this type.
     *
     * @param string $left SMT term of one value.
     * @param string $right SMT term of the other value.
     * @return string Boolean SMT term.
     */
    public function identical(string $left, string $right): string;

    /**
     * Converts a value to this type where PHP passes it unchanged, as when returning it from a function declaring this type.
     *
     * @param ExpressionData $value Value to convert.
     * @return ExpressionData The value represented in this type.
     * @throws UnsupportedException When values of the value's type are not values of this type.
     */
    public function accept(ExpressionData $value): ExpressionData;
}
