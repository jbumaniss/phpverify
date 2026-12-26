<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PhpParser\Node\Stmt;
use PhpParser\ParserFactory;
use PHPVerify\Analysis\Exception\UnsupportedException;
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
     * @param GenerationSolver $solver Solver whose limits apply to each declaration: once to its inputs and once to its expectations.
     * @param LiteralReader $literals Reads the literals of declarations.
     * @param InputGenerator $inputs Selects inputs.
     * @param ExpectationOracle $oracle Establishes outcomes.
     */
    public function __construct(
        private SourceVerifier $verifier,
        private GenerationSolver $solver,
        private LiteralReader $literals,
        private InputGenerator $inputs,
        private ExpectationOracle $oracle,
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

        return new self(
            $verifier,
            $bounded,
            new LiteralReader($contracts ?? new ContractReader((new ParserFactory())->createForHostVersion()), $limits),
            new InputGenerator($bounded, $limits, $candidates, new WitnessFinder($bounded, $candidates)),
            new ExpectationOracle(new ValueEstablisher($bounded)),
        );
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
            return new TestPlanData($declaration, notes: [$obstacle]);
        }
        $cases = $skipped = [];
        try {
            $exploration = $this->verifier->explore($declaration, $project);
            $this->solver->begin();
            $selection = $this->inputs->generate($exploration, $this->literals->read($declaration->function, $project->scope->classes()->enums()));
        } catch (UnsupportedException $exception) {
            return new TestPlanData($declaration, notes: [$exception->getMessage()]);
        }
        $this->solver->begin();
        foreach ($selection->inputs as $input) {
            try {
                $cases[] = new TestCaseData($input, $this->oracle->expect($exploration, $input));
            } catch (UnestablishedException|GenerationLimitException $exception) {
                $skipped[] = new SkippedInputData($input, $exception->getMessage());
            }
        }

        return new TestPlanData($declaration, $cases, $skipped, $selection->notes);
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
            $function->name->toLowerString() === '__construct' => 'Constructors return nothing to compare.',
            default => null,
        };
    }
}
