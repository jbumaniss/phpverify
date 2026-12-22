<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Execution\ProofObligationCollector;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\Verification\Data\ObligationViolationData;

/**
 * Checks collected proof obligations with a solver.
 */
class ObligationChecker
{
    /**
     * @param Solver $solver Decides satisfiability of violation conditions.
     */
    public function __construct(private readonly Solver $solver) {}

    /**
     * Finds the first property, in obligation order, whose violation is reachable or undecided.
     *
     * @param array<string, string> $symbols Solver constant mapped to its SMT sort.
     * @param string $precondition SMT precondition including parameter domains.
     * @param ProofObligationCollector $obligations Collected violation conditions.
     * @return ObligationViolationData|null First violation, or null when every obligation holds.
     */
    public function firstViolation(array $symbols, string $precondition, ProofObligationCollector $obligations): ?ObligationViolationData
    {
        foreach (ObligationEnum::cases() as $obligation) {
            $violation = $this->check($symbols, $precondition, $obligation, $obligations->conditions($obligation));
            if ($violation !== null) {
                return $violation;
            }
        }

        return null;
    }

    /**
     * Checks one property's violation conditions.
     *
     * @param array<string, string> $symbols Solver constant mapped to its SMT sort.
     * @param string $precondition SMT precondition.
     * @param ObligationEnum $obligation Property being checked.
     * @param list<string> $conditions Violating path conditions.
     * @return ObligationViolationData|null Violation, or null when no condition is reachable.
     */
    private function check(array $symbols, string $precondition, ObligationEnum $obligation, array $conditions): ?ObligationViolationData
    {
        if ($conditions === []) {
            return null;
        }

        $result = $this->solver->check($symbols, SmtBuilder::and($precondition, SmtBuilder::or(...$conditions)));

        return $result->status === SolverStatus::Unsatisfiable ? null : new ObligationViolationData($obligation, $result);
    }
}
