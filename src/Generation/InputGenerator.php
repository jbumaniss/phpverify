<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Generation\Data\InputData;
use PHPVerify\Generation\Data\InputSelectionData;
use PHPVerify\Generation\Data\MaterialData;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Policy\CandidateValuePolicy;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Generation\Value\ScalarValue;
use PHPVerify\Generation\Value\ValueInterface;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\Verification\Data\ExplorationData;

/**
 * Selects inputs of a function: one for each symbolic path found feasible, then the boundary values of every parameter.
 *
 * The paths are symbolic, so inputs for all of them do not cover every execution of the function.
 */
class InputGenerator
{
    /**
     * @param GenerationSolver $solver Decides feasibility within the limits.
     * @param GenerationLimitsPolicy $limits Most inputs.
     * @param CandidateValuePolicy $candidates Values to try.
     * @param WitnessFinder $witnesses Finds the arguments that reach a goal.
     */
    public function __construct(
        private readonly GenerationSolver $solver,
        private readonly GenerationLimitsPolicy $limits,
        private readonly CandidateValuePolicy $candidates,
        private readonly WitnessFinder $witnesses,
    ) {}

    /**
     * Selects inputs.
     *
     * @param ExplorationData $exploration Explored function.
     * @param MaterialData $material Literals and objects to use.
     * @param int|null $limit Most inputs, or null for the limit of the policy.
     * @return InputSelectionData Distinct inputs, all satisfying the preconditions, in a reproducible order.
     * @throws UnsupportedException When a parameter's type has no supported values.
     */
    public function generate(ExplorationData $exploration, MaterialData $material, ?int $limit = null): InputSelectionData
    {
        $limit ??= $this->limits->maxInputs();
        $inputs = $notes = [];
        try {
            foreach ($this->goals($exploration) as $purpose => $path) {
                if (count($inputs) >= $limit) {
                    $notes[] = "Further paths were not tried: the limit of {$limit} inputs was reached.";
                    break;
                }
                $values = $this->witnesses->find($exploration, $path, $material);
                if ($values !== null) {
                    self::add($inputs, new InputData($values, $purpose));
                } elseif ($this->solver->check($exploration->symbols, SmtBuilder::and($exploration->precondition, $path))->status !== SolverStatus::Unsatisfiable) {
                    $notes[] = "No input found for the {$purpose}.";
                }
            }
            foreach ($inputs === [] ? [] : $this->boundaries($exploration, $material, $inputs[array_key_first($inputs)]) as [$name, $value]) {
                if (count($inputs) >= $limit) {
                    $notes[] = "Further boundary values were not tried: the limit of {$limit} inputs was reached.";
                    break;
                }
                $values = $this->atBoundary($exploration, $material, $inputs[array_key_first($inputs)], $name, $value);
                if ($values !== null) {
                    self::add($inputs, new InputData($values, "boundary value {$value->code()} of \${$name}"));
                }
            }
        } catch (GenerationLimitException $exception) {
            $notes[] = 'Further inputs were not tried. ' . $exception->getMessage();
        }

        return new InputSelectionData(array_values($inputs), $notes);
    }

    /**
     * Lists the path conditions to reach.
     *
     * @param ExplorationData $exploration Explored function.
     * @return array<string, string> Boolean SMT condition by description.
     */
    private function goals(ExplorationData $exploration): array
    {
        $goals = [];
        foreach ($exploration->returns as $index => $return) {
            $goals['return path ' . ($index + 1)] = $return->point->path;
        }
        foreach ($exploration->throws as $index => $throw) {
            $goals['exceptional path ' . ($index + 1)] = $throw->point->path;
        }

        return $goals;
    }

    /**
     * Lists the boundary values of the parameters, taking one of each in turn so that a limit affects all alike.
     *
     * An integer's boundaries include the values around the other integer arguments of the base input.
     *
     * @param ExplorationData $exploration Explored function.
     * @param MaterialData $material Literals and objects to use.
     * @param InputData $base Input whose other arguments are kept where possible.
     * @return iterable<array{string, ValueInterface}> Parameter names and values.
     * @throws UnsupportedException When a type has no supported values.
     */
    private function boundaries(ExplorationData $exploration, MaterialData $material, InputData $base): iterable
    {
        $values = [];
        foreach ($exploration->signature->parameters as $name => $parameter) {
            $others = $parameter->sort->equals(SortEnum::Int) ? $this->nearOthers($base, $name) : [];
            $values[$name] = [...$others, ...$this->candidates->boundary($parameter->sort, $material)];
        }
        for ($index = 0; $index < max([0, ...array_map(count(...), $values)]); ++$index) {
            foreach ($values as $name => $candidates) {
                if (isset($candidates[$index])) {
                    yield [$name, $candidates[$index]];
                }
            }
        }
    }

    /**
     * Lists the values at and next to the other integer arguments of an input.
     *
     * @param InputData $base Input.
     * @param string $name Parameter whose values are listed.
     * @return list<ScalarValue> Values.
     */
    private function nearOthers(InputData $base, string $name): array
    {
        $near = [];
        foreach (array_diff_key($base->values, [$name => true]) as $other) {
            if ($other instanceof ScalarValue && is_int($other->value)) {
                array_push($near, ...array_filter([$other->value, $other->value + 1, $other->value - 1], is_int(...)));
            }
        }

        return array_map(static fn (int $value): ScalarValue => new ScalarValue($value), array_values(array_unique($near)));
    }

    /**
     * Completes a boundary value to an input, keeping the base input's other arguments where possible.
     *
     * @param ExplorationData $exploration Explored function.
     * @param MaterialData $material Literals and objects to use.
     * @param InputData $base Base input.
     * @param string $name Parameter at its boundary.
     * @param ValueInterface $value Boundary value.
     * @return array<string, ValueInterface>|null Arguments, or null when the preconditions exclude the value or none was found.
     * @throws UnsupportedException When a type has no supported values.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function atBoundary(ExplorationData $exploration, MaterialData $material, InputData $base, string $name, ValueInterface $value): ?array
    {
        $kept = new InputData([...$base->values, $name => $value], '');
        $required = fn (string $condition): bool => $this->solver->isSatisfiable($exploration->symbols, SmtBuilder::and($exploration->precondition, $condition));

        return match (true) {
            $required($kept->matches($exploration)) => $kept->values,
            count($base->values) === 1, !$required((new InputData([$name => $value], ''))->matches($exploration)) => null,
            default => $this->witnesses->find($exploration, SmtBuilder::true(), $material, [$name => $value]),
        };
    }

    /**
     * Adds an input unless the same arguments are already present.
     *
     * @param array<string, InputData> $inputs Inputs by description.
     * @param InputData $input Input.
     */
    private static function add(array &$inputs, InputData $input): void
    {
        $inputs[$input->describe()] ??= $input;
    }
}
