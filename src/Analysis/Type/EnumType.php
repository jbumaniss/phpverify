<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\EnumModelData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Type of the cases of one enum declared in the analysed source.
 *
 * A value is the position of a case in declaration order, so the domain is finite and a `match` over every case is
 * exhaustive. PHP code never sees the position: a case is not an integer, an object with state, or a case of
 * another enum.
 */
final readonly class EnumType implements TypeInterface, IdentityComparableInterface
{
    /**
     * @param EnumModelData $model Cases of the enum.
     */
    public function __construct(public EnumModelData $model) {}

    /**
     * Returns the enum type of a value's type, looking through a nullable type.
     *
     * @param TypeInterface $type Value type.
     * @return EnumType|null Enum type, or null for values that are not enum cases.
     */
    public static function of(TypeInterface $type): ?self
    {
        $inner = $type instanceof NullableType ? $type->inner : $type;

        return $inner instanceof self ? $inner : null;
    }

    /**
     * Returns the value of a case.
     *
     * @param string $name Case name.
     * @return ExpressionData|null Case value, or null when the enum has no such case.
     */
    public function case(string $name): ?ExpressionData
    {
        $position = $this->model->position($name);

        return $position === null ? null : new ExpressionData($this, SmtBuilder::integer($position));
    }

    /**
     * Reads a property PHP gives every case: its name, or its backing value.
     *
     * @param ExpressionData $case Case of this enum.
     * @param string $name Property name.
     * @return ExpressionData Constant of the case, safe where the case is.
     * @throws UnsupportedException For other properties, `value` of a unit enum and enums without cases.
     */
    public function property(ExpressionData $case, string $name): ExpressionData
    {
        $string = new ByteStringType();
        [$type, $constants] = match (true) {
            $this->model->cases === [] => [$string, []],
            $name === 'name' => [$string, array_map(static fn (int|string $name): string => SmtBuilder::string((string) $name), array_keys($this->model->cases))],
            $name === 'value' && $this->model->backing !== null => [$this->model->backing, array_map(self::constant(...), array_values($this->model->cases))],
            default => [$string, []],
        };
        $last = array_pop($constants) ?? throw new UnsupportedException("Unsupported access to property {$this->name()}::\${$name}.");
        $term = PhpArraySmt::bind([$case->requireSort($this)->term], static function (string $position) use ($constants, $last): string {
            foreach (array_reverse($constants, true) as $index => $constant) {
                $last = SmtBuilder::apply('ite', SmtBuilder::apply('=', $position, SmtBuilder::integer($index)), $constant, $last);
            }

            return $last;
        });

        return new ExpressionData($type, $term, $case->safe);
    }

    /**
     * Finds the case with a backing value, as `tryFrom()` does.
     *
     * @param ExpressionData $value Value of exactly the backing type, since PHP's conversion of others depends on the caller.
     * @return ExpressionData Nullable case: null when no case has the value.
     * @throws UnsupportedException For values of another type.
     */
    public function caseOf(ExpressionData $value): ExpressionData
    {
        $backing = $this->model->backing ?? throw new UnsupportedException("Unsupported conversion of a value to {$this->name()}, which has no backing values.");
        $type = new NullableType($this);
        $term = PhpArraySmt::bind([$value->requireSort($backing)->term], function (string $searched) use ($type, $backing): string {
            $found = SmtBuilder::null($type->smtSort());
            foreach (array_values($this->model->cases) as $position => $constant) {
                $found = SmtBuilder::apply('ite', $backing->identical($searched, self::constant($constant)), SmtBuilder::some(SmtBuilder::integer($position), $type->smtSort()), $found);
            }

            return $found;
        });

        return new ExpressionData($type, $term, $value->safe);
    }

    /**
     * Returns the list of all cases in declaration order, as `cases()` does.
     *
     * @return ExpressionData List of cases.
     */
    public function cases(): ExpressionData
    {
        $positions = array_map(SmtBuilder::integer(...), array_keys(array_values($this->model->cases)));

        return new ExpressionData(new ArrayType($this), PhpArraySmt::listOf($positions, $this->smtSort()));
    }

    /**
     * Builds the constant of a backing value.
     *
     * @param int|string|null $value Backing value.
     * @return string SMT constant.
     */
    private static function constant(int|string|null $value): string
    {
        return is_int($value) ? SmtBuilder::integer($value) : SmtBuilder::string((string) $value);
    }

    /** @inheritDoc */
    public function name(): string
    {
        return $this->model->name;
    }

    /** @inheritDoc */
    public function smtSort(): string
    {
        return 'Int';
    }

    /** @inheritDoc */
    public function equals(TypeInterface $other): bool
    {
        return $other instanceof self && $other->model->key === $this->model->key;
    }

    /** @inheritDoc */
    public function domain(string $term, IntegerSemanticsInterface $integers): string
    {
        return SmtBuilder::and(
            SmtBuilder::apply('<=', '0', $term),
            SmtBuilder::apply('<', $term, SmtBuilder::integer(count($this->model->cases))),
        );
    }

    /** @inheritDoc */
    public function nullness(string $term): string
    {
        return SmtBuilder::false();
    }

    /** @inheritDoc */
    public function withoutNull(ExpressionData $value): ExpressionData
    {
        return $value->requireSort($this);
    }

    /** @inheritDoc */
    public function falsy(string $term): string
    {
        return SmtBuilder::false();
    }

    /**
     * PHP cannot convert a case to a string, not even one of a string-backed enum.
     *
     * @inheritDoc
     */
    public function stringValue(string $term): string
    {
        throw new UnsupportedException("Unsupported conversion of {$this->name()} to string.");
    }

    /** @inheritDoc */
    public function identical(string $left, string $right): string
    {
        return SmtBuilder::apply('=', $left, $right);
    }

    /**
     * A case is never identical to a value that is null or a case of another enum.
     *
     * @inheritDoc
     */
    public function identicalTo(string $term, ExpressionData $other): ?string
    {
        $enum = self::of($other->sort);

        return $enum === null || $enum->equals($this) ? null : SmtBuilder::false();
    }

    /** @inheritDoc */
    public function accept(ExpressionData $value): ExpressionData
    {
        return $value->requireSort($this);
    }
}
