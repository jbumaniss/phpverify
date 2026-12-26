<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PhpParser\Node\Stmt;
use PhpParser\ParserFactory;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Generation\Data\SkippedInputData;
use PHPVerify\Generation\Data\TestCaseData;
use PHPVerify\Generation\Data\TestPlanData;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Exception\UnestablishedException;
use PHPVerify\Generation\Policy\CandidateValuePolicy;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Project\Data\VerifiedDeclarationData;
use PHPVerify\Project\Data\VerifiedProjectData;
use PHPVerify\Solver\Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationStatus;

/**
 * Plans the test cases of verified declarations.
 */
final readonly class TestPlanner
{
    /**
     * @param SourceVerifier $verifier Explores verified declarations.
     * @param GenerationSolver $solver Solver whose limits apply to each declaration: once to the objects it needs, once to the states method calls bring them into, once to its inputs and once to its expectations.
     * @param LiteralReader $literals Reads the literals of declarations.
     * @param ObjectBuilder $objects Builds the objects inputs need.
     * @param InputGenerator $inputs Selects inputs.
     * @param ExpectationOracle $oracle Establishes outcomes.
     * @param RepetitionGuard $repetitions Rejects inputs a loop may take too long for.
     */
    public function __construct(
        private SourceVerifier $verifier,
        private GenerationSolver $solver,
        private LiteralReader $literals,
        private ObjectBuilder $objects,
        private InputGenerator $inputs,
        private ExpectationOracle $oracle,
        private RepetitionGuard $repetitions,
    ) {}

    /**
     * Creates a planner of the default services.
     *
     * @param SourceVerifier $verifier Explores verified declarations.
     * @param Solver $solver Decides the queries of generation.
     * @param GenerationLimitsPolicy $limits Limits per declaration.
     * @param CandidateValuePolicy $candidates Values to try.
     * @param ContractReader|null $contracts Reads contracts; null parses them for the running PHP version.
     * @return self Planner.
     */
    public static function create(
        SourceVerifier $verifier,
        Solver $solver,
        GenerationLimitsPolicy $limits = new GenerationLimitsPolicy(),
        CandidateValuePolicy $candidates = new CandidateValuePolicy(),
        ?ContractReader $contracts = null,
    ): self {
        $bounded = new GenerationSolver($solver, $limits);
        $contracts ??= new ContractReader((new ParserFactory())->createForHostVersion());
        $literals = new LiteralReader($contracts, $limits);
        $inputs = new InputGenerator($bounded, $limits, $candidates, new WitnessFinder($bounded, $candidates));
        $values = new ValueEstablisher($bounded, $limits);
        $states = new StateEstablisher($values);
        $repetitions = new RepetitionGuard($limits);
        $sequences = new SequenceExplorer($verifier, $contracts, $literals, $inputs, $states, $repetitions, $limits);

        return new self($verifier, $bounded, $literals, new ObjectBuilder($verifier, $literals, $inputs, $states, $sequences, $bounded, $limits), $inputs, new ExpectationOracle($values), $repetitions);
    }

    /**
     * Plans the test cases of a declaration.
     *
     * @param VerifiedDeclarationData $declaration Declaration of $project.
     * @param VerifiedProjectData $project Verified project.
     * @return TestPlanData Cases, and the reasons for everything left out.
     */
    public function plan(VerifiedDeclarationData $declaration, VerifiedProjectData $project): TestPlanData
    {
        $obstacle = $this->obstacle($declaration);
        if ($obstacle !== null) {
            return new TestPlanData($declaration, notes: [$obstacle], decided: $declaration->result->status === VerificationStatus::Verified);
        }
        $cases = $skipped = [];
        $material = null;
        $this->solver->begin();
        try {
            $exploration = $this->verifier->explore($declaration, $project);
            $material = $this->objects->build(
                array_values(array_map(static fn (ExpressionData $parameter): TypeInterface => $parameter->sort, $exploration->signature->parameters)),
                $this->literals->read($declaration->function, $project->scope->classes()->enums()),
                $project,
            );
            $this->solver->proceed();
            $selection = $this->inputs->generate($exploration, $material);
        } catch (UnsupportedException $exception) {
            return new TestPlanData($declaration, notes: [$exception->getMessage()], decided: ($material === null || $material->complete) && $this->solver->hasDecided());
        }
        $this->solver->proceed();
        foreach ($selection->inputs as $input) {
            try {
                $this->repetitions->admit($declaration->function, $input->values, $project);
                $cases[] = new TestCaseData($input, $this->oracle->expect($exploration, $input));
            } catch (UnestablishedException|GenerationLimitException $exception) {
                $skipped[] = new SkippedInputData($input, $exception->getMessage());
            }
        }

        return new TestPlanData($declaration, $cases, $skipped, [...array_values($material->obstacles), ...$material->notes, ...$selection->notes], $material->complete && $this->solver->hasDecided());
    }

    /**
     * Explains why a declaration cannot be called by a test at all.
     *
     * @param VerifiedDeclarationData $declaration Declaration.
     * @return string|null Reason, or null when it can.
     */
    private function obstacle(VerifiedDeclarationData $declaration): ?string
    {
        $function = $declaration->function;

        return match (true) {
            $declaration->result->status !== VerificationStatus::Verified => "Not verified ({$declaration->result->status->value}): {$declaration->result->message}",
            $declaration->nested => 'Declarations inside another function exist only once it has run.',
            $function instanceof Stmt\Function_ => null,
            $declaration->class instanceof Stmt\Trait_ => 'Methods of traits are not called directly.',
            $declaration->class?->namespacedName === null => 'Methods of anonymous classes cannot be called by name.',
            !$function->isPublic() => 'Only public methods can be called by a test.',
            default => null,
        };
    }
}
