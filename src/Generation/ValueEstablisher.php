<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\EnumType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Exception\UnestablishedException;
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
     * @param ModelReader $models Reads the value to confirm.
     */
    public function __construct(private GenerationSolver $solver, private ModelReader $models = new ModelReader()) {}

    /**
     * Establishes a value.
     *
     * The value of one model is only a proposal: it is returned when no other value is possible.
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
        return match (true) {
            $term->sort instanceof NullableType => $this->nullable($symbols, $condition, $term, $term->sort),
            $term->sort->equals(SortEnum::Int), $term->sort->equals(SortEnum::Bool), $term->sort->equals(new ByteStringType()), $term->sort instanceof EnumType => $this->scalar($symbols, $condition, $term),
            default => throw new UnestablishedException("results of type {$term->sort->name()} are not compared"),
        };
    }

    /**
     * Establishes whether a nullable term is null, and its value otherwise.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition Boolean SMT condition.
     * @param ExpressionData $term Nullable term.
     * @param NullableType $type Its type.
     * @return ValueInterface Value.
     * @throws UnestablishedException When it is not established.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function nullable(array $symbols, string $condition, ExpressionData $term, NullableType $type): ValueInterface
    {
        $null = $type->nullness($term->term);
        if ($this->isPossible($symbols, SmtBuilder::and($condition, $null))) {
            $this->requireImpossible($symbols, SmtBuilder::and($condition, SmtBuilder::not($null)));

            return new ScalarValue(null);
        }

        return $this->establish($symbols, $condition, $type->withoutNull($term));
    }

    /**
     * Establishes the value of a term one literal denotes.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition Boolean SMT condition.
     * @param ExpressionData $term Term.
     * @return ValueInterface Value.
     * @throws UnestablishedException When it is not established.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function scalar(array $symbols, string $condition, ExpressionData $term): ValueInterface
    {
        $result = $this->solver->check([...$symbols, self::SYMBOL => $term->sort->smtSort()], SmtBuilder::and($condition, SmtBuilder::apply('=', self::SYMBOL, $term->term)));
        $value = $result->status === SolverStatus::Satisfiable ? $this->models->read((string) $result->model, self::SYMBOL, $term->sort) : null;
        if ($value === null) {
            throw new UnestablishedException('the solver gave no readable value');
        }
        $this->requireImpossible($symbols, SmtBuilder::and($condition, SmtBuilder::not($value->equals($term))));

        return $value;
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

    /**
     * Requires that a value differing from the proposed one is impossible.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition Condition of another value.
     * @throws UnestablishedException When it is possible or undecided.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function requireImpossible(array $symbols, string $condition): void
    {
        if ($this->isPossible($symbols, $condition)) {
            throw new UnestablishedException('the contract does not determine the result');
        }
    }
}
