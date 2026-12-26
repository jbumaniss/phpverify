<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Policy;

use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\EnumType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Generation\Data\MaterialData;
use PHPVerify\Generation\Value\ArrayValue;
use PHPVerify\Generation\Value\EnumCaseValue;
use PHPVerify\Generation\Value\ObjectValue;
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
     * @param MaterialData $material Literals and objects to use.
     * @return list<ValueInterface> Distinct candidates in order of preference.
     * @throws UnsupportedException For types without supported values.
     */
    public function representative(TypeInterface $type, int $position, MaterialData $material): array
    {
        if ($type instanceof NullableType) {
            return $this->isUnavailable($type->inner, $material) ? [new ScalarValue(null)] : [...$this->representative($type->inner, $position, $material), new ScalarValue(null)];
        }

        $typical = match (true) {
            $type->equals(SortEnum::Int) => self::scalars(self::rotate([3, 5, 7, 12], $position)),
            $type->equals(SortEnum::Bool) => self::scalars(self::rotate([true, false], $position)),
            $type->equals(new ByteStringType()) => self::scalars(self::rotate(['abc', 'hello', 'x', 'phpverify'], $position)),
            $type instanceof EnumType => self::rotate($this->cases($type), $position),
            $type instanceof ArrayType => $this->arrays($type, $position, $material),
            $type instanceof ObjectType => self::rotate($this->objects($type, $material), $position),
            default => throw new UnsupportedException("Inputs of type {$type->name()} cannot be generated."),
        };

        return self::distinct([...$typical, ...$this->boundary($type, $material)]);
    }

    /**
     * Lists the values at which behaviour is likely to change.
     *
     * @param TypeInterface $type Parameter type.
     * @param MaterialData $material Literals and objects to use.
     * @return list<ValueInterface> Distinct candidates in order of preference.
     * @throws UnsupportedException For types without supported values.
     */
    public function boundary(TypeInterface $type, MaterialData $material): array
    {
        return self::distinct(match (true) {
            $type instanceof NullableType => [new ScalarValue(null), ...($this->isUnavailable($type->inner, $material) ? [] : $this->boundary($type->inner, $material))],
            $type->equals(SortEnum::Int) => self::scalars([...self::near($material->literals->integers), 0, 1, -1, PHP_INT_MAX, PHP_INT_MIN]),
            $type->equals(SortEnum::Bool) => self::scalars([true, false]),
            $type->equals(new ByteStringType()) => self::scalars([...$material->literals->strings, '', '0', ' ', ...$this->lengths($material->literals->integers)]),
            $type instanceof EnumType => $this->cases($type),
            $type instanceof ArrayType => [ArrayValue::literal([]), ...$this->arrays($type, 0, $material), ...array_map(static fn (ValueInterface $value): ArrayValue => ArrayValue::literal([$value]), $this->boundary($type->value, $material))],
            $type instanceof ObjectType => $this->objects($type, $material),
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
     * Returns the most elements of a generated array.
     *
     * @return int Number of elements.
     */
    protected function maxElements(): int
    {
        return 8;
    }

    /**
     * Lists arrays of typical elements: lists, and arrays with string keys for parameters that require them.
     *
     * @param ArrayType $type Array type.
     * @param int $position Position of the parameter.
     * @param MaterialData $material Literals and objects to use.
     * @return list<ArrayValue> Arrays.
     * @throws UnsupportedException When the element type has no supported values.
     */
    private function arrays(ArrayType $type, int $position, MaterialData $material): array
    {
        $elements = $this->representative($type->value, $position, $material);
        $fill = static fn (array $keys): ArrayValue => ArrayValue::literal(array_combine($keys, array_map(static fn (int $index): ValueInterface => $elements[$index % count($elements)], array_keys($keys))));
        $lengths = array_filter(self::near($material->literals->integers), fn (int $length): bool => $length > 2 && $length <= $this->maxElements());
        $names = array_values(array_filter($material->literals->strings, static fn (string $name): bool => is_string(array_key_first([$name => true]))));

        return [
            $fill([0, 1]),
            $fill([0]),
            ArrayValue::literal(array_reverse($fill([0, 1])->elements)),
            ArrayValue::literal([$elements[0], $elements[0]]),
            ...array_map(static fn (int $length): ArrayValue => $fill(range(0, $length - 1)), array_values($lengths)),
            $fill(['a', 'b']),
            ...($names === [] ? [] : [$fill($names)]),
            ...array_map(static fn (string $name): ArrayValue => $fill([$name]), $names),
        ];
    }

    /**
     * Lists the constructed objects of a class.
     *
     * @param ObjectType $type Class.
     * @param MaterialData $material Literals and objects to use.
     * @return list<ObjectValue> Objects.
     * @throws UnsupportedException When there are none.
     */
    private function objects(ObjectType $type, MaterialData $material): array
    {
        return $material->objects[$type->key] ?? throw new UnsupportedException($material->obstacles[$type->key] ?? "Inputs of type {$type->name()} cannot be generated.");
    }

    /**
     * Tells whether a type has no values because no object could be constructed.
     *
     * @param TypeInterface $type Type.
     * @param MaterialData $material Literals and objects to use.
     * @return bool True for classes without objects.
     */
    private function isUnavailable(TypeInterface $type, MaterialData $material): bool
    {
        return $type instanceof ObjectType && !isset($material->objects[$type->key]);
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
