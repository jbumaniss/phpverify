<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Generation\Data\LiteralsData;
use PHPVerify\Generation\Data\MaterialData;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Exception\UnestablishedException;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Generation\Value\ObjectValue;
use PHPVerify\Project\Data\VerifiedProjectData;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationStatus;

/**
 * Builds objects with their verified public constructors and brings them into further states with their verified
 * public methods. Objects are never given a state in any other way.
 */
final readonly class ObjectBuilder
{
    /**
     * @param SourceVerifier $verifier Explores verified constructors.
     * @param LiteralReader $literals Reads the literals of constructors.
     * @param InputGenerator $inputs Selects constructor arguments.
     * @param StateEstablisher $states Establishes the state constructors leave.
     * @param SequenceExplorer $sequences Finds the states method calls reach.
     * @param GenerationSolver $solver Solver whose limits apply once to construction and once to the calls after it.
     * @param GenerationLimitsPolicy $limits Most objects per class and deepest nesting.
     */
    public function __construct(
        private SourceVerifier $verifier,
        private LiteralReader $literals,
        private InputGenerator $inputs,
        private StateEstablisher $states,
        private SequenceExplorer $sequences,
        private GenerationSolver $solver,
        private GenerationLimitsPolicy $limits,
    ) {}

    /**
     * Builds objects of all classes among types: first as constructed, then in the states method calls reach.
     *
     * The arguments of constructors and of these calls are objects as constructed.
     *
     * @param list<TypeInterface> $types Parameter types.
     * @param LiteralsData $literals Literals of the function the objects are for, which arguments are taken from too.
     * @param VerifiedProjectData $project Verified project.
     * @return MaterialData Literals with the objects, and the reasons where there are none or states may be missing.
     */
    public function build(array $types, LiteralsData $literals, VerifiedProjectData $project): MaterialData
    {
        $material = $this->construct($types, $literals, $project, 0);
        $objects = $notes = [];
        $complete = $material->complete;
        foreach ($this->limits->maxCalls() > 0 ? $material->objects : [] as $key => $constructed) {
            $this->solver->proceed(intdiv($this->limits->maxSetupSolverCalls(), count($material->objects)));
            $selection = $this->sequences->explore(
                $constructed[0]->type,
                $constructed,
                $literals,
                $project,
                fn (array $types, LiteralsData $literals): MaterialData => $this->construct($types, $literals, $project, 1),
            );
            $objects[$key] = [...$constructed, ...$selection->objects];
            $notes = [...$notes, ...$selection->notes];
            $complete = $complete && $selection->complete;
        }

        return new MaterialData($literals, [...$material->objects, ...$objects], $material->obstacles, $notes, $complete);
    }

    /**
     * Constructs objects of all classes among types.
     *
     * @param list<TypeInterface> $types Parameter types.
     * @param LiteralsData $literals Literals of the function the objects are for.
     * @param VerifiedProjectData $project Verified project.
     * @param int $depth Number of objects these are nested in.
     * @return MaterialData Literals with the constructed objects, and the reasons where there are none.
     */
    private function construct(array $types, LiteralsData $literals, VerifiedProjectData $project, int $depth): MaterialData
    {
        $objects = $obstacles = [];
        foreach (array_filter(array_map(ObjectType::of(...), $types)) as $type) {
            if (isset($objects[$type->key]) || isset($obstacles[$type->key])) {
                continue;
            }
            try {
                $objects[$type->key] = $this->objects($type, $literals, $project, $depth);
            } catch (UnsupportedException|UnestablishedException|GenerationLimitException $exception) {
                $obstacles[$type->key] = "No {$type->name()} object can be constructed: {$exception->getMessage()}";
            }
        }

        return new MaterialData($literals, $objects, $obstacles, complete: $obstacles === []);
    }

    /**
     * Constructs objects of one class.
     *
     * @param ObjectType $type Class.
     * @param LiteralsData $literals Literals of the function the objects are for.
     * @param VerifiedProjectData $project Verified project.
     * @param int $depth Number of objects these are nested in.
     * @return non-empty-list<ObjectValue> Objects in distinct states.
     * @throws UnsupportedException When the constructor cannot be used.
     * @throws UnestablishedException When no arguments establish a complete state.
     * @throws GenerationLimitException When a limit is exceeded before an object was constructed.
     */
    private function objects(ObjectType $type, LiteralsData $literals, VerifiedProjectData $project, int $depth): array
    {
        if ($depth >= $this->limits->maxDepth()) {
            throw new UnsupportedException("objects are nested more than {$this->limits->maxDepth()} deep.");
        }
        $constructor = $type->model()->method('__construct');
        $declaration = $constructor === null ? null : $project->declaration($constructor);
        if ($declaration?->result->status !== VerificationStatus::Verified || !$declaration->function->isPublic()) {
            throw new UnsupportedException('the class has no verified public constructor.');
        }
        $exploration = $this->verifier->explore($declaration, $project);
        $merged = $literals->with($this->literals->read($declaration->function, $project->scope->classes()->enums()));
        $material = $this->construct(array_values(array_map(static fn (ExpressionData $parameter): TypeInterface => $parameter->sort, $exploration->signature->parameters)), $merged, $project, $depth + 1);
        $objects = [];
        $failure = null;
        foreach ($this->inputs->generate($exploration, $material, $this->limits->maxObjects())->inputs as $input) {
            try {
                $object = $this->states->construct($exploration, $input);
                $objects[$object->state()] ??= $object;
            } catch (UnestablishedException|GenerationLimitException $exception) {
                $failure ??= $exception;
                if ($exception instanceof GenerationLimitException) {
                    break;
                }
            }
        }

        return $objects === [] ? throw $failure ?? new UnestablishedException('no constructor arguments were found.') : array_values($objects);
    }
}
