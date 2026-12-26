<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\EnumType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Exception\UnestablishedException;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Generation\Value\ArrayValue;
use PHPVerify\Generation\Value\ScalarValue;
use PHPVerify\Generation\Value\ValueInterface;
use PHPVerify\Solver\SolverStatus;

/**
 * Establishes the one value a term has under a condition.
 */
final readonly class ValueEstablisher
{
    private const string SYMBOL = 'g!value';

    /**
     * @param GenerationSolver $solver Decides formulas within the limits.
     * @param GenerationLimitsPolicy $limits Most elements of a compared array.
     * @param ModelReader $models Reads the values to confirm.
     */
    public function __construct(
        private GenerationSolver $solver,
        private GenerationLimitsPolicy $limits = new GenerationLimitsPolicy(),
        private ModelReader $models = new ModelReader(),
    ) {}

    /**
     * Establishes a value.
     *
     * Values of models are only proposals: the complete value is returned when no other one is possible.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition Satisfiable Boolean SMT condition.
     * @param ExpressionData $term Term whose value is wanted.
     * @return ValueInterface Value of the term wherever the condition holds.
     * @throws UnestablishedException When several values are possible, the solver is undecided or the type is unsupported.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    public function establish(array $symbols, string $condition, ExpressionData $term): ValueInterface
    {
        $value = $this->propose($symbols, $condition, $term);
        if ($this->isPossible($symbols, SmtBuilder::and($condition, SmtBuilder::not($value->equals($term))))) {
            throw new UnestablishedException('the contract does not determine the result');
        }

        return $value;
    }

    /**
     * Finds a possible value.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition Boolean SMT condition.
     * @param ExpressionData $term Term.
     * @return ValueInterface Value of some model, or parts of several ones when the term has more than one value.
     * @throws UnestablishedException When none was found or the type is unsupported.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function propose(array $symbols, string $condition, ExpressionData $term): ValueInterface
    {
        $type = $term->sort;

        return match (true) {
            $type instanceof NullableType => $this->isPossible($symbols, SmtBuilder::and($condition, $type->nullness($term->term)))
                ? new ScalarValue(null)
                : $this->propose($symbols, $condition, $type->withoutNull($term)),
            $type instanceof ArrayType => $this->proposeArray($symbols, $condition, $term, $type),
            $type->equals(SortEnum::Int), $type->equals(SortEnum::Bool), $type->equals(new ByteStringType()), $type instanceof EnumType => $this->values($symbols, $condition, [$term])[0]
                ?? throw new UnestablishedException('the solver gave no readable value'),
            default => throw new UnestablishedException("results of type {$type->name()} are not compared"),
        };
    }

    /**
     * Finds a possible array.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition Boolean SMT condition.
     * @param ExpressionData $term Array.
     * @param ArrayType $type Its type.
     * @return ArrayValue Array.
     * @throws UnestablishedException When none was found or it is too large.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function proposeArray(array $symbols, string $condition, ExpressionData $term, ArrayType $type): ArrayValue
    {
        $size = $this->propose($symbols, $condition, new ExpressionData(SortEnum::Int, PhpArraySmt::count($term->term)));
        $count = $size instanceof ScalarValue && is_int($size->value) ? $size->value : throw new \LogicException('Not a count.');
        if ($count > $this->limits->maxElements()) {
            throw new UnestablishedException("arrays of more than {$this->limits->maxElements()} elements are not compared");
        }
        $condition = SmtBuilder::and($condition, $size->equals(new ExpressionData(SortEnum::Int, PhpArraySmt::count($term->term))));
        $elements = [];
        for ($position = 0; $position < $count; ++$position) {
            $key = PhpArraySmt::keyAt($term->term, (string) $position);
            [$isInteger, $integer, $string] = $this->values($symbols, $condition, [
                new ExpressionData(SortEnum::Bool, PhpArraySmt::isIntKey($key)),
                new ExpressionData(SortEnum::Int, "(key_int {$key})"),
                new ExpressionData(new ByteStringType(), "(key_str {$key})"),
            ]);
            $name = ($isInteger?->value === true ? $integer : $string)->value ?? throw new UnestablishedException('the solver gave no readable array key');
            $elements[$name] = $this->propose($symbols, $condition, new ExpressionData($type->value, PhpArraySmt::valueAt($term->term, (string) $position)));
        }

        return new ArrayValue($elements);
    }

    /**
     * Reads the values terms have in one model.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition Boolean SMT condition.
     * @param list<ExpressionData> $terms Terms one literal denotes the values of.
     * @return list<ValueInterface|null> Value of each term, or null where it is not readable.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function values(array $symbols, string $condition, array $terms): array
    {
        $equations = [];
        foreach ($terms as $index => $term) {
            $symbols[self::SYMBOL . $index] = $term->sort->smtSort();
            $equations[] = SmtBuilder::apply('=', self::SYMBOL . $index, $term->term);
        }
        $result = $this->solver->check($symbols, SmtBuilder::and($condition, ...$equations));
        if ($result->model === null) {
            $this->solver->leaveOpen();
        }

        return array_map(
            fn (int $index): ?ValueInterface => $result->status === SolverStatus::Satisfiable ? $this->models->read((string) $result->model, self::SYMBOL . $index, $terms[$index]->sort) : null,
            array_keys($terms),
        );
    }

    /**
     * Decides whether a condition is possible.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition Boolean SMT condition.
     * @return bool True when it is satisfiable.
     * @throws UnestablishedException When the solver is undecided.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    public function isPossible(array $symbols, string $condition): bool
    {
        return $condition !== SmtBuilder::false() && match ($this->solver->check($symbols, $condition)->status) {
            SolverStatus::Satisfiable => true,
            SolverStatus::Unsatisfiable => false,
            SolverStatus::Unknown => throw new UnestablishedException('the solver did not decide the outcome'),
        };
    }
}
