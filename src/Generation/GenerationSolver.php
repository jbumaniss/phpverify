<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\SolverResult;
use PHPVerify\Solver\SolverStatus;

/**
 * Asks the solver within the limits of one function's generation.
 */
final class GenerationSolver
{
    private int $calls = 0;

    private int $undecided = 0;

    private bool $decided = true;

    /**
     * @param Solver $solver Decides satisfiability.
     * @param GenerationLimitsPolicy $limits Most queries and most undecided ones.
     */
    public function __construct(private readonly Solver $solver, private readonly GenerationLimitsPolicy $limits) {}

    /**
     * Starts the generation for another function.
     */
    public function begin(): void
    {
        $this->decided = true;
        $this->proceed();
    }

    /**
     * Starts the next step of the same function with the full limits.
     */
    public function proceed(): void
    {
        $this->calls = $this->undecided = 0;
    }

    /**
     * Records that an answer needed for the current function was not obtained.
     */
    public function leaveOpen(): void
    {
        $this->decided = false;
    }

    /**
     * Tells whether every query of the current function was answered within the limits.
     *
     * @return bool False when another solver or machine might have answered more.
     */
    public function hasDecided(): bool
    {
        return $this->decided;
    }

    /**
     * Decides a formula.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $formula Boolean SMT term.
     * @return SolverResult Outcome; undecided formulas are counted.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    public function check(array $symbols, string $formula): SolverResult
    {
        if (++$this->calls > $this->limits->maxSolverCalls()) {
            $this->leaveOpen();
            throw new GenerationLimitException("The limit of {$this->limits->maxSolverCalls()} solver queries was reached.");
        }
        $result = $this->solver->check($symbols, $formula);
        if ($result->status === SolverStatus::Unknown) {
            $this->leaveOpen();
            if (++$this->undecided > $this->limits->maxUndecided()) {
                throw new GenerationLimitException("The solver left more than {$this->limits->maxUndecided()} queries undecided.");
            }
        }

        return $result;
    }

    /**
     * Tells whether a formula is certainly satisfiable.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $formula Boolean SMT term.
     * @return bool False when it is not satisfiable or not decided.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    public function isSatisfiable(array $symbols, string $formula): bool
    {
        return $this->check($symbols, $formula)->status === SolverStatus::Satisfiable;
    }
}
