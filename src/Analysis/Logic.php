<?php

declare(strict_types=1);

namespace PHPVerify\Analysis;

final class Logic
{
    public const MIN_INT = '(- 9223372036854775808)';
    public const MAX_INT = '9223372036854775807';

    public static function and(string ...$terms): string
    {
        $terms = array_values(array_filter($terms, static fn (string $term): bool => $term !== 'true'));

        return match (count($terms)) {
            0 => 'true',
            1 => $terms[0],
            default => '(and ' . implode(' ', $terms) . ')',
        };
    }

    public static function or(string ...$terms): string
    {
        $terms = array_values(array_filter($terms, static fn (string $term): bool => $term !== 'false'));

        return match (count($terms)) {
            0 => 'false',
            1 => $terms[0],
            default => '(or ' . implode(' ', $terms) . ')',
        };
    }

    public static function not(string $term): string
    {
        return match ($term) {
            'true' => 'false',
            'false' => 'true',
            default => "(not $term)",
        };
    }

    public static function integerRange(string $term): string
    {
        return '(and (<= ' . self::MIN_INT . " $term) (<= $term " . self::MAX_INT . '))';
    }
}
