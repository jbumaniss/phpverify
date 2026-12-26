<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\EnumType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Generation\Value\EnumCaseValue;
use PHPVerify\Generation\Value\ScalarValue;
use PHPVerify\Generation\Value\ValueInterface;

/**
 * Reads the value of one constant from the `get-value` answer of a solver.
 *
 * A model is one of possibly many, so a value read from it is a guess until a further query confirms it.
 */
final readonly class ModelReader
{
    /**
     * Reads a constant.
     *
     * @param string $model Answer such as `((v_x (- 3)) (v_s "a"))`.
     * @param string $name Constant name.
     * @param TypeInterface $type Type of the constant.
     * @return ValueInterface|null Value, or null when the answer has none of this type in a known notation.
     */
    public function read(string $model, string $name, TypeInterface $type): ?ValueInterface
    {
        $literal = preg_match('/\(' . preg_quote($name, '/') . '\s+("(?:[^"]|"")*"|\(-\s+\d+\)|[^\s()"]+)\)/', $model, $match) === 1 ? $match[1] : null;

        return match (true) {
            $literal === null => null,
            $type->equals(SortEnum::Int) => self::scalar(self::integer($literal)),
            $type->equals(SortEnum::Bool) => self::scalar(['true' => true, 'false' => false][$literal] ?? null),
            $type->equals(new ByteStringType()) => self::scalar(self::string($literal)),
            $type instanceof EnumType => self::enumCase($type, self::integer($literal)),
            default => null,
        };
    }

    /**
     * Wraps a scalar.
     *
     * @param int|bool|string|null $value Scalar, or null when it was not readable.
     * @return ScalarValue|null Value, or null.
     */
    private static function scalar(int|bool|string|null $value): ?ScalarValue
    {
        return $value === null ? null : new ScalarValue($value);
    }

    /**
     * Reads an integer.
     *
     * @param string $literal SMT literal.
     * @return int|null Integer within the range of PHP, or null.
     */
    private static function integer(string $literal): ?int
    {
        $value = filter_var(preg_replace('/^\(-\s+(\d+)\)$/', '-$1', $literal), FILTER_VALIDATE_INT);

        return $value === false ? null : $value;
    }

    /**
     * Reads a byte string.
     *
     * @param string $literal SMT literal with `""` for a quote and escapes for unprintable characters.
     * @return string|null Bytes, or null for characters that are not bytes and other literals.
     */
    private static function string(string $literal): ?string
    {
        if (!str_starts_with($literal, '"')) {
            return null;
        }
        $bytes = true;
        $value = preg_replace_callback('/\\\\u(?:\{([0-9a-fA-F]{1,5})\}|([0-9a-fA-F]{4}))/', static function (array $match) use (&$bytes): string {
            $code = (int) hexdec($match[1] !== '' ? $match[1] : $match[2]);
            $bytes = $bytes && $code < 256;

            return chr($code % 256);
        }, str_replace('""', '"', substr($literal, 1, -1)));

        return $bytes ? $value : null;
    }

    /**
     * Finds an enum case by position.
     *
     * @param EnumType $type Enum.
     * @param int|null $position Position, or null when it was not readable.
     * @return EnumCaseValue|null Case, or null.
     */
    private static function enumCase(EnumType $type, ?int $position): ?EnumCaseValue
    {
        $case = array_keys($type->model->cases)[$position ?? -1] ?? null;

        return $case === null ? null : new EnumCaseValue($type, (string) $case);
    }
}
