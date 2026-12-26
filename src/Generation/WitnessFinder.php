<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Generation\Data\MaterialData;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Policy\CandidateValuePolicy;
use PHPVerify\Generation\Value\ScalarValue;
use PHPVerify\Generation\Value\ValueInterface;
use PHPVerify\Verification\Data\ExplorationData;

/**
 * Finds arguments that satisfy the preconditions and a goal, such as the condition of one path.
 *
 * Every argument is the first candidate for which the rest can still be completed, so the choice depends only on
 * the candidates and on satisfiability, never on the model a solver returns.
 */
class WitnessFinder
{
    /**
     * @param GenerationSolver $solver Decides which candidates are possible.
     * @param CandidateValuePolicy $candidates Values to try in order.
     */
    public function __construct(private readonly GenerationSolver $solver, private readonly CandidateValuePolicy $candidates) {}

    /**
     * Finds arguments.
     *
     * @param ExplorationData $exploration Explored function.
     * @param string $goal Boolean SMT condition the arguments must allow.
     * @param MaterialData $material Literals and objects to use.
     * @param array<string, ValueInterface> $fixed Arguments already chosen.
     * @return array<string, ValueInterface>|null Value of every parameter in declaration order; null when none was found.
     * @throws UnsupportedException When a parameter's type has no candidates.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    public function find(ExplorationData $exploration, string $goal, MaterialData $material, array $fixed = []): ?array
    {
        $parameters = $exploration->signature->parameters;
        $candidates = $this->candidatesFor(array_diff_key($parameters, $fixed), $material);
        $formula = SmtBuilder::and($exploration->precondition, $goal, ...$this->conditions($exploration, $fixed));
        $chosen = $this->uniformChoice($exploration, $formula, $candidates);
        if ($chosen === null && $candidates === [] && $fixed !== []) {
            return null;
        }
        foreach ($chosen === null ? $candidates : [] as $name => $values) {
            $value = $this->firstPossible($exploration, $formula, $name, $values) ?? $this->nearestToZero($exploration, $formula, $parameters[$name]);
            if ($value === null) {
                return null;
            }
            $fixed[$name] = $value;
            $formula = SmtBuilder::and($formula, $value->equals($parameters[$name], $exploration->entry));
        }

        return array_replace(array_intersect_key($parameters, $fixed + ($chosen ?? [])), $fixed, $chosen ?? []);
    }

    /**
     * Lists the candidates of parameters.
     *
     * @param array<string, ExpressionData> $parameters Symbolic parameters.
     * @param MaterialData $material Literals and objects to use.
     * @return array<string, list<ValueInterface>> Candidates by parameter name.
     * @throws UnsupportedException When a type has none.
     */
    private function candidatesFor(array $parameters, MaterialData $material): array
    {
        $candidates = [];
        foreach (array_keys($parameters) as $position => $name) {
            $candidates[$name] = $this->candidates->representative($parameters[$name]->sort, $position, $material);
        }

        return $candidates;
    }

    /**
     * Tries the most preferred candidates of all parameters together, which saves queries when little is required.
     *
     * @param ExplorationData $exploration Explored function.
     * @param string $formula Condition to satisfy.
     * @param array<string, list<ValueInterface>> $candidates Candidates by parameter name.
     * @return array<string, ValueInterface>|null Values, or null when these do not satisfy the condition.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function uniformChoice(ExplorationData $exploration, string $formula, array $candidates): ?array
    {
        if (in_array([], $candidates, true)) {
            return null;
        }
        $first = array_map(static fn (array $values): ValueInterface => $values[0], $candidates);

        return $this->solver->isSatisfiable($exploration->symbols, SmtBuilder::and($formula, ...$this->conditions($exploration, $first))) ? $first : null;
    }

    /**
     * Finds the first candidate that satisfies a condition, by bisection.
     *
     * @param ExplorationData $exploration Explored function.
     * @param string $formula Condition to satisfy.
     * @param string $name Parameter name.
     * @param list<ValueInterface> $values Candidates in order.
     * @return ValueInterface|null First possible candidate, or null when none is known to be.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function firstPossible(ExplorationData $exploration, string $formula, string $name, array $values): ?ValueInterface
    {
        $possible = fn (array $some): bool => $some !== [] && $this->solver->isSatisfiable($exploration->symbols, SmtBuilder::and($formula, SmtBuilder::or(...array_map(
            static fn (ValueInterface $value): string => $value->equals($exploration->signature->parameters[$name], $exploration->entry),
            $some,
        ))));
        if (!$possible($values)) {
            return null;
        }
        while (count($values) > 1) {
            $half = array_slice($values, 0, intdiv(count($values), 2));
            $values = $possible($half) ? $half : array_slice($values, count($half));
        }

        return $values[0];
    }

    /**
     * Finds the possible integer with the least absolute value when no candidate is possible, as for `$x % 1000 === 77`.
     *
     * @param ExplorationData $exploration Explored function.
     * @param string $formula Condition to satisfy.
     * @param ExpressionData $parameter Symbolic parameter.
     * @return ValueInterface|null Integer, or null for other types and impossible conditions.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function nearestToZero(ExplorationData $exploration, string $formula, ExpressionData $parameter): ?ValueInterface
    {
        if (!$parameter->sort->equals(SortEnum::Int)) {
            return null;
        }
        $within = fn (int $bound): bool => $this->solver->isSatisfiable($exploration->symbols, SmtBuilder::and(
            $formula,
            SmtBuilder::apply('<=', SmtBuilder::integer(-$bound), $parameter->term),
            SmtBuilder::apply('<=', $parameter->term, SmtBuilder::integer($bound)),
        ));
        $high = 1;
        while (!$within($high)) {
            if ($high === PHP_INT_MAX) {
                return null;
            }
            $high = $high > intdiv(PHP_INT_MAX, 1024) ? PHP_INT_MAX : $high * 1024;
        }
        $low = 0;
        while ($low < $high) {
            $middle = $low + intdiv($high - $low, 2);
            $within($middle) ? $high = $middle : $low = $middle + 1;
        }

        return $this->solver->isSatisfiable($exploration->symbols, SmtBuilder::and($formula, SmtBuilder::apply('=', $parameter->term, SmtBuilder::integer($low))))
            ? new ScalarValue($low)
            : new ScalarValue(-$low);
    }

    /**
     * Builds the conditions that parameters have given values.
     *
     * @param ExplorationData $exploration Explored function.
     * @param array<string, ValueInterface> $values Values by parameter name.
     * @return list<string> Boolean SMT terms.
     */
    private function conditions(ExplorationData $exploration, array $values): array
    {
        return array_map(
            static fn (string $name, ValueInterface $value): string => $value->equals($exploration->signature->parameters[$name], $exploration->entry),
            array_keys($values),
            $values,
        );
    }
}
