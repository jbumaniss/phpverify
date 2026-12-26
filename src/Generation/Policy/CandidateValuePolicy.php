<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Policy;

use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\EnumType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Generation\Data\LiteralsData;
use PHPVerify\Generation\Value\EnumCaseValue;
use PHPVerify\Generation\Value\ScalarValue;
use PHPVerify\Generation\Value\ValueInterface;

/**
 * Decides which concrete values are tried for a parameter, in which order; override to try others.
 *
 * The order alone decides which value is chosen, never a model the solver happens to find.
 */
class CandidateValuePolicy
{
    /**
     * Lists ordinary values, the most typical first, then the boundary values.
     *
     * @param TypeInterface $type Parameter type.
     * @param int $position Position of the parameter, which rotates the values so that parameters differ from each other.
     * @param LiteralsData $literals Literals of the function.
     * @return list<ValueInterface> Distinct candidates in order of preference.
     * @throws UnsupportedException For types without supported values.
     */
    public function representative(TypeInterface $type, int $position, LiteralsData $literals): array
    {
        if ($type instanceof NullableType) {
            return [...$this->representative($type->inner, $position, $literals), new ScalarValue(null)];
        }

        $typical = match (true) {
            $type->equals(SortEnum::Int) => self::scalars(self::rotate([3, 5, 7, 12], $position)),
            $type->equals(SortEnum::Bool) => self::scalars(self::rotate([true, false], $position)),
            $type->equals(new ByteStringType()) => self::scalars(self::rotate(['abc', 'hello', 'x', 'phpverify'], $position)),
            $type instanceof EnumType => self::rotate($this->cases($type), $position),
            default => throw new UnsupportedException("Inputs of type {$type->name()} cannot be generated."),
        };

        return self::distinct([...$typical, ...$this->boundary($type, $literals)]);
    }

    /**
     * Lists the values at which behaviour is likely to change.
     *
     * @param TypeInterface $type Parameter type.
     * @param LiteralsData $literals Literals of the function.
     * @return list<ValueInterface> Distinct candidates in order of preference.
     * @throws UnsupportedException For types without supported values.
     */
    public function boundary(TypeInterface $type, LiteralsData $literals): array
    {
        return self::distinct(match (true) {
            $type instanceof NullableType => [new ScalarValue(null), ...$this->boundary($type->inner, $literals)],
            $type->equals(SortEnum::Int) => self::scalars([0, 1, -1, ...self::near($literals->integers), PHP_INT_MAX, PHP_INT_MIN]),
            $type->equals(SortEnum::Bool) => self::scalars([true, false]),
            $type->equals(new ByteStringType()) => self::scalars(['', '0', ' ', ...$literals->strings, ...$this->lengths($literals->integers)]),
            $type instanceof EnumType => $this->cases($type),
            default => throw new UnsupportedException("Inputs of type {$type->name()} cannot be generated."),
        });
    }

    /**
     * Returns the longest string generated because an integer literal may be a length.
     *
     * @return int Length in bytes.
     */
    protected function maxLength(): int
    {
        return 64;
    }

    /**
     * Lists the cases of an enum.
     *
     * @param EnumType $type Enum.
     * @return list<EnumCaseValue> Cases in declaration order.
     */
    private function cases(EnumType $type): array
    {
        return array_map(static fn (int|string $case): EnumCaseValue => new EnumCaseValue($type, (string) $case), array_keys($type->model->cases));
    }

    /**
     * Lists integers with their neighbours, within the range of PHP integers.
     *
     * @param list<int> $integers Integers.
     * @return list<int> Each integer, its successor and its predecessor.
     */
    private static function near(array $integers): array
    {
        $values = array_merge(...array_map(static fn (int $integer): array => [$integer, $integer + 1, $integer - 1], $integers));

        return array_values(array_filter($values, is_int(...)));
    }

    /**
     * Lists strings whose lengths are near integers.
     *
     * @param list<int> $integers Integers.
     * @return list<string> Strings.
     */
    private function lengths(array $integers): array
    {
        $lengths = array_filter(self::near($integers), fn (int $length): bool => $length > 0 && $length <= $this->maxLength());

        return array_values(array_map(static fn (int $length): string => str_repeat('a', $length), $lengths));
    }

    /**
     * Wraps scalars.
     *
     * @param list<int|bool|string> $values Values.
     * @return list<ScalarValue> Wrapped values.
     */
    private static function scalars(array $values): array
    {
        return array_map(static fn (int|bool|string $value): ScalarValue => new ScalarValue($value), $values);
    }

    /**
     * Starts a list at another position.
     *
     * @template T
     * @param list<T> $values Values.
     * @param int $position Number of values moved to the end.
     * @return list<T> Rotated values.
     */
    private static function rotate(array $values, int $position): array
    {
        $offset = $values === [] ? 0 : $position % count($values);

        return [...array_slice($values, $offset), ...array_slice($values, 0, $offset)];
    }

    /**
     * Removes repeated values.
     *
     * @param list<ValueInterface> $values Values.
     * @return list<ValueInterface> First occurrence of each value.
     */
    private static function distinct(array $values): array
    {
        $distinct = [];
        foreach ($values as $value) {
            $distinct[$value->code()] ??= $value;
        }

        return array_values($distinct);
    }
}
