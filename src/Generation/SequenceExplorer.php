<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Contract\Data\FrameTargetData;
use PHPVerify\Generation\Data\InputData;
use PHPVerify\Generation\Data\LiteralsData;
use PHPVerify\Generation\Data\MaterialData;
use PHPVerify\Generation\Data\SetupMethodData;
use PHPVerify\Generation\Data\StateSelectionData;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Exception\UnestablishedException;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Generation\Value\ObjectValue;
use PHPVerify\Project\Data\VerifiedProjectData;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationStatus;

/**
 * Finds states of objects that sequences of their verified public methods reach.
 *
 * The search is breadth-first and bounded, so it finds examples and never all reachable states.
 */
final readonly class SequenceExplorer
{
    /**
     * @param SourceVerifier $verifier Explores verified methods.
     * @param ContractReader $contracts Tells which methods may change their object.
     * @param LiteralReader $literals Reads the literals of methods.
     * @param InputGenerator $inputs Selects arguments.
     * @param StateEstablisher $states Establishes the state after each call.
     * @param RepetitionGuard $repetitions Rejects calls that may take too long.
     * @param GenerationLimitsPolicy $limits Longest sequence, most states and most arguments.
     */
    public function __construct(
        private SourceVerifier $verifier,
        private ContractReader $contracts,
        private LiteralReader $literals,
        private InputGenerator $inputs,
        private StateEstablisher $states,
        private RepetitionGuard $repetitions,
        private GenerationLimitsPolicy $limits,
    ) {}

    /**
     * Finds states different from given ones.
     *
     * @param ObjectType $type Class.
     * @param list<ObjectValue> $constructed Objects to start from.
     * @param LiteralsData $literals Literals of the function the objects are for.
     * @param VerifiedProjectData $project Verified project.
     * @param \Closure(list<TypeInterface>, LiteralsData): MaterialData $arguments Provides the objects methods are given.
     * @return StateSelectionData Objects in distinct states, those of shorter sequences first.
     */
    public function explore(ObjectType $type, array $constructed, LiteralsData $literals, VerifiedProjectData $project, \Closure $arguments): StateSelectionData
    {
        $found = $notes = [];
        $complete = true;
        try {
            [$methods, $notes, $complete] = $this->methods($type, $literals, $project, $arguments);
            $known = array_fill_keys(array_map(static fn (ObjectValue $object): string => $object->state(), $constructed), true);
            $limited = false;
            $sources = $constructed;
            for ($remaining = $methods === [] ? 0 : $this->limits->maxCalls(); $remaining > 0 && $sources !== []; --$remaining) {
                $quota = count($found) + (int) ceil(($this->limits->maxStates() - count($found)) / $remaining);
                $reached = [];
                foreach ($this->calls($sources, $methods) as [$method, $input]) {
                    if (count($found) >= $quota) {
                        $limited = true;
                        break;
                    }
                    try {
                        $object = $this->after($method, $input, $project);
                    } catch (UnestablishedException $exception) {
                        $notes[] = "Some states after {$type->name()}::{$method->method->name->toString()}() were not explored: {$exception->getMessage()}";
                        continue;
                    }
                    if (!isset($known[$object->state()])) {
                        $known[$object->state()] = true;
                        $reached[] = $found[] = $object;
                    }
                }
                $sources = $reached;
            }
            if ($limited) {
                $notes[] = "Further states of {$type->name()} were not explored: at most {$this->limits->maxStates()} are, a share of them for each length of a sequence.";
            } elseif ($sources !== [] && $methods !== []) {
                $notes[] = "States of {$type->name()} that need more than {$this->limits->maxCalls()} method calls were not explored.";
            }
        } catch (GenerationLimitException $exception) {
            $notes[] = "Further states of {$type->name()} were not explored. {$exception->getMessage()}";
        }

        return new StateSelectionData($found, array_values(array_unique($notes)), $complete);
    }

    /**
     * Explores the public methods that may change their object.
     *
     * @param ObjectType $type Class.
     * @param LiteralsData $literals Literals of the function the objects are for.
     * @param VerifiedProjectData $project Verified project.
     * @param \Closure(list<TypeInterface>, LiteralsData): MaterialData $arguments Provides the objects methods are given.
     * @return array{list<SetupMethodData>, list<string>, bool} Methods in declaration order, why others are not used, and whether that is final.
     */
    private function methods(ObjectType $type, LiteralsData $literals, VerifiedProjectData $project, \Closure $arguments): array
    {
        $methods = $notes = [];
        $complete = true;
        foreach ($type->model()->methods as $method) {
            $declaration = $project->declaration($method);
            if ($declaration === null || !$method->isPublic() || $method->isStatic() || !$this->changesReceiver($method)) {
                continue;
            }
            $name = "{$type->name()}::{$method->name->toString()}()";
            if ($declaration->result->status !== VerificationStatus::Verified) {
                $notes[] = "States after {$name} were not explored: it is not verified.";
                $complete = false;
                continue;
            }
            try {
                $exploration = $this->verifier->explore($declaration, $project);
                $parameters = array_diff_key($exploration->signature->parameters, ['this' => true]);
                $material = $arguments(
                    array_values(array_map(static fn (ExpressionData $parameter): TypeInterface => $parameter->sort, $parameters)),
                    $literals->with($this->literals->read($method, $project->scope->classes()->enums())),
                );
                $complete = $complete && $material->complete;
                $notes = [...$notes, ...array_map(static fn (string $obstacle): string => "States after {$name} may be missing. {$obstacle}", array_values($material->obstacles))];
                $methods[] = new SetupMethodData($method, $exploration, $material);
            } catch (UnsupportedException $exception) {
                $notes[] = "States after {$name} were not explored: {$exception->getMessage()}";
            }
        }

        return [$methods, $notes, $complete];
    }

    /**
     * Tells whether a method's contract permits it to change the object it is called on.
     *
     * @param Stmt\ClassMethod $method Method.
     * @return bool False for constructors too.
     */
    private function changesReceiver(Stmt\ClassMethod $method): bool
    {
        return $method->name->toLowerString() !== '__construct'
            && array_filter($this->contracts->read($method)->modifies, static fn (FrameTargetData $target): bool => $target->variable === 'this') !== [];
    }

    /**
     * Lists calls of all methods on all objects: first each with its preferred arguments, then with further ones, so
     * that a limit affects all methods alike.
     *
     * @param list<ObjectValue> $objects Objects.
     * @param list<SetupMethodData> $methods Methods.
     * @return iterable<array{SetupMethodData, InputData}> Methods and arguments, the object among them.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function calls(array $objects, array $methods): iterable
    {
        $inputs = [];
        for ($turn = 0; $turn < $this->limits->maxSetups(); ++$turn) {
            foreach ($objects as $source => $object) {
                foreach ($methods as $index => $method) {
                    $inputs[$source][$index] ??= $this->inputs($method, $object);
                    if (isset($inputs[$source][$index][$turn])) {
                        yield [$method, $inputs[$source][$index][$turn]];
                    }
                }
            }
        }
    }

    /**
     * Selects arguments of a method.
     *
     * @param SetupMethodData $method Method.
     * @param ObjectValue $object Object to call it on.
     * @return list<InputData> Arguments with which it may return.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function inputs(SetupMethodData $method, ObjectValue $object): array
    {
        try {
            return $this->inputs->generate($method->exploration, $method->material, $this->limits->maxSetups(), $object)->inputs;
        } catch (UnsupportedException) {
            return [];
        }
    }

    /**
     * Establishes the state after a call.
     *
     * @param SetupMethodData $method Method.
     * @param InputData $input Arguments, the object among them.
     * @param VerifiedProjectData $project Verified project.
     * @return ObjectValue Object after the call.
     * @throws UnestablishedException When the call may take too long or its effect is not established.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function after(SetupMethodData $method, InputData $input, VerifiedProjectData $project): ObjectValue
    {
        $this->repetitions->admit($method->method, $input->values, $project);

        return $this->states->call($method->exploration, $method->method->name->toString(), $input);
    }
}
