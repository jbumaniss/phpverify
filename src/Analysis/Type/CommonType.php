<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;

/**
 * Finds one type for values that may take each other's place, as branches of an expression or elements of an array.
 */
final class CommonType
{
    /**
     * Returns the first of the values' types, or of their nullable variants, that accepts every value.
     *
     * @param list<ExpressionData> $values Values.
     * @return TypeInterface|null Common type, or null when there is none.
     */
    public static function of(array $values): ?TypeInterface
    {
        foreach (self::candidates($values) as $candidate) {
            if (array_filter($values, static fn (ExpressionData $value): bool => !$value->convertsTo($candidate)) === []) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Lists the types to try, each value's own before its nullable variant.
     *
     * @param list<ExpressionData> $values Values.
     * @return list<TypeInterface> Candidate types.
     */
    private static function candidates(array $values): array
    {
        $candidates = [];
        foreach ($values as $value) {
            $type = $value->sort;
            $candidates[] = $type;
            if (!$type instanceof NullType && !$type instanceof NullableType) {
                $candidates[] = new NullableType($type);
            }
        }

        return $candidates;
    }
}
