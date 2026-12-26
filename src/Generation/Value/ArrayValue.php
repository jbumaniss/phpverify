<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Value;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\TypeInterface;

/**
 * An array with its elements in order.
 */
final readonly class ArrayValue implements TermValueInterface
{
    /**
     * @param array<int|string, ValueInterface> $elements Elements by key.
     * @param int|null $next Next key PHP would append with, `PHP_INT_MIN` before the first integer key; null when it is not known.
     */
    public function __construct(public array $elements, public ?int $next = null) {}

    /**
     * Creates the array an array literal gives.
     *
     * @param array<int|string, ValueInterface> $elements Elements by key.
     * @return self Array.
     */
    public static function literal(array $elements): self
    {
        $integers = array_filter(array_keys($elements), is_int(...));
        $largest = $integers === [] ? null : max($integers);

        return new self($elements, match ($largest) {
            null => PHP_INT_MIN,
            PHP_INT_MAX => PHP_INT_MAX,
            default => $largest + 1,
        });
    }

    /** @inheritDoc */
    public function equals(ExpressionData $symbol, ?HeapData $heap = null): string
    {
        $term = $this->term($symbol->sort);
        if ($term !== null) {
            return SmtBuilder::apply('=', $symbol->term, $term);
        }
        if ($symbol->sort instanceof NullableType) {
            return SmtBuilder::and(SmtBuilder::not($symbol->sort->nullness($symbol->term)), $this->equals($symbol->sort->withoutNull($symbol), $heap));
        }
        $conditions = [SmtBuilder::apply('=', PhpArraySmt::count($symbol->term), (string) count($this->elements))];
        foreach (array_keys($this->elements) as $position => $key) {
            $conditions[] = SmtBuilder::apply('=', PhpArraySmt::keyAt($symbol->term, (string) $position), self::key($key));
            $conditions[] = $this->elements[$key]->equals(new ExpressionData(self::arrayType($symbol->sort)->value, PhpArraySmt::valueAt($symbol->term, (string) $position)), $heap);
        }

        return SmtBuilder::and(...$conditions);
    }

    /**
     * Writes the array as the term an array literal has.
     *
     * Arrays with the same elements and next key behave alike, so one term may stand for all of them; solvers
     * decide it far faster than separate conditions on the elements.
     *
     * @param TypeInterface $type Array type, or nullable array type.
     * @return string|null SMT term, or null when the next key or an element is not known precisely enough.
     * @throws UnsupportedException When the type does not admit the array.
     */
    public function term(TypeInterface $type): ?string
    {
        if ($type instanceof NullableType) {
            $term = $this->term($type->inner);

            return $term === null ? null : SmtBuilder::some($term, $type->smtSort());
        }
        $elementType = self::arrayType($type)->value;
        $entries = [];
        foreach ($this->elements as $key => $element) {
            $term = $element instanceof TermValueInterface ? $element->term($elementType) : null;
            if ($term === null) {
                return null;
            }
            $entries[] = [self::key($key), $term];
        }

        return $this->next === null ? null : PhpArraySmt::literal($entries, $elementType->smtSort(), $this->next);
    }

    /**
     * Requires an array type.
     *
     * @param TypeInterface $type Type.
     * @return ArrayType The type.
     * @throws UnsupportedException When it is another type.
     */
    private static function arrayType(TypeInterface $type): ArrayType
    {
        return $type instanceof ArrayType ? $type : throw new UnsupportedException("Expected {$type->name()}, got an array.");
    }

    /**
     * Writes a key.
     *
     * @param int|string $key PHP array key.
     * @return string SMT term.
     */
    private static function key(int|string $key): string
    {
        return is_int($key) ? PhpArraySmt::intKey(SmtBuilder::integer($key)) : PhpArraySmt::plainStringKey(SmtBuilder::string($key));
    }

    /** @inheritDoc */
    public function code(): string
    {
        $list = array_is_list($this->elements);

        return '[' . implode(', ', array_map(
            static fn (int|string $key, ValueInterface $value): string => ($list ? '' : (new ScalarValue($key))->code() . ' => ') . $value->code(),
            array_keys($this->elements),
            $this->elements,
        )) . ']';
    }
}
