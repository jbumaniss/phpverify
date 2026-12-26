<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Smt\SmtBuilder;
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

    private int $limit;

    private float $started;

    /**
     * @param Solver $solver Decides satisfiability.
     * @param GenerationLimitsPolicy $limits Most queries, most undecided ones and most seconds.
     * @param (\Closure(): float)|null $clock Returns the seconds since any fixed moment; null uses the system's timer.
     */
    public function __construct(private readonly Solver $solver, private readonly GenerationLimitsPolicy $limits, private readonly ?\Closure $clock = null)
    {
        $this->begin();
    }

    /**
     * Starts the generation for another function.
     */
    public function begin(): void
    {
        $this->decided = true;
        $this->started = $this->now();
        $this->proceed();
    }

    /**
     * Starts the next step of the same function with limits of its own, except for the time, which all steps share.
     *
     * @param int|null $limit Most queries, or null for the limit of the policy.
     */
    public function proceed(?int $limit = null): void
    {
        $this->limit = $limit ?? $this->limits->maxSolverCalls();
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
     * Constants for the state of objects are bound in the formula, so that they are no part of the model: Z3 may never
     * finish writing out their values, which nothing reads. Z3 sometimes decides only one of the two forms, so a formula
     * left undecided is asked once more with these constants declared, which counts as a further query and is left out
     * once the time is over.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $formula Boolean SMT term.
     * @return SolverResult Outcome; undecided formulas are counted.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    public function check(array $symbols, string $formula): SolverResult
    {
        if (++$this->calls > $this->limit) {
            $this->leaveOpen();
            throw new GenerationLimitException("The limit of {$this->limit} solver queries was reached.");
        }
        if ($this->isOver()) {
            $this->leaveOpen();
            throw new GenerationLimitException("The limit of {$this->limits->maxSeconds()} seconds was reached.");
        }
        $heap = array_filter($symbols, static fn (string $sort): bool => str_starts_with($sort, '(Array Int '));
        $result = $this->solver->check(array_diff_key($symbols, $heap), SmtBuilder::exists($heap, $formula));
        if ($result->status === SolverStatus::Unknown && $heap !== [] && $this->calls < $this->limit && !$this->isOver()) {
            ++$this->calls;
            $result = $this->solver->check($symbols, $formula);
        }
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

    /**
     * Tells whether the time for the current function is over.
     *
     * @return bool True when no further query may be asked.
     */
    private function isOver(): bool
    {
        return $this->now() - $this->started >= $this->limits->maxSeconds();
    }

    /**
     * Reads the clock.
     *
     * @return float Seconds.
     */
    private function now(): float
    {
        return $this->clock === null ? hrtime(true) / 1e9 : ($this->clock)();
    }
}
