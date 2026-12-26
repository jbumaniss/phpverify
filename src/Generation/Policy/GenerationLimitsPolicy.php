<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Policy;

/**
 * Bounds of generation for one function; override to compute them differently.
 */
readonly class GenerationLimitsPolicy
{
    /**
     * @param int $solverCalls Most solver queries.
     * @param int $undecided Most queries the solver may leave undecided before generation stops.
     * @param int $inputs Most inputs.
     * @param int $literals Most integers and most strings of the source used as candidates.
     */
    public function __construct(
        private int $solverCalls = 300,
        private int $undecided = 3,
        private int $inputs = 20,
        private int $literals = 6,
    ) {}

    /**
     * Returns the most solver queries for one function.
     *
     * @return int Number of queries.
     */
    public function maxSolverCalls(): int
    {
        return $this->solverCalls;
    }

    /**
     * Returns the most undecided queries for one function.
     *
     * @return int Number of queries.
     */
    public function maxUndecided(): int
    {
        return $this->undecided;
    }

    /**
     * Returns the most inputs for one function.
     *
     * @return int Number of inputs.
     */
    public function maxInputs(): int
    {
        return $this->inputs;
    }

    /**
     * Returns the most literals of one type used as candidates.
     *
     * @return int Number of literals.
     */
    public function maxLiterals(): int
    {
        return $this->literals;
    }
}
