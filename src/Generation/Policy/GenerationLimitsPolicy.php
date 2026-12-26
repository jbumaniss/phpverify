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
     * @param int $objects Most objects constructed per class.
     * @param int $depth Deepest nesting of constructed objects.
     * @param int $elements Most elements of an array that is compared.
     * @param int $repetitions Largest integer, in either direction, given to code with a loop.
     * @param int $calls Most method calls that bring an object into a state after its constructor; 0 for none.
     * @param int $states Most states per class that are reached by such calls.
     * @param int $setups Most argument lists tried for one method in one state.
     * @param int $setupSolverCalls Most solver queries for all such states.
     * @param int $seconds Seconds after which no further query is asked.
     */
    public function __construct(
        private int $solverCalls = 300,
        private int $undecided = 3,
        private int $inputs = 20,
        private int $literals = 6,
        private int $objects = 12,
        private int $depth = 3,
        private int $elements = 16,
        private int $repetitions = 10_000,
        private int $calls = 3,
        private int $states = 16,
        private int $setups = 3,
        private int $setupSolverCalls = 600,
        private int $seconds = 60,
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

    /**
     * Returns the most objects constructed per class.
     *
     * @return int Number of objects.
     */
    public function maxObjects(): int
    {
        return $this->objects;
    }

    /**
     * Returns the deepest nesting of constructed objects.
     *
     * @return int Number of levels.
     */
    public function maxDepth(): int
    {
        return $this->depth;
    }

    /**
     * Returns the most elements of an array that is compared.
     *
     * @return int Number of elements.
     */
    public function maxElements(): int
    {
        return $this->elements;
    }

    /**
     * Returns the largest integer given to code with a loop, which may repeat about as often.
     *
     * @return int Largest absolute value.
     */
    public function maxRepetitions(): int
    {
        return $this->repetitions;
    }

    /**
     * Returns the most method calls that bring an object into a state after its constructor.
     *
     * @return int Number of calls; 0 uses objects only as constructed.
     */
    public function maxCalls(): int
    {
        return $this->calls;
    }

    /**
     * Returns the most states of one class that are reached by method calls.
     *
     * @return int Number of states.
     */
    public function maxStates(): int
    {
        return $this->states;
    }

    /**
     * Returns the most argument lists tried for one method in one state.
     *
     * @return int Number of argument lists.
     */
    public function maxSetups(): int
    {
        return $this->setups;
    }

    /**
     * Returns the most solver queries for the states method calls reach, shared by the classes one function needs.
     *
     * @return int Number of queries.
     */
    public function maxSetupSolverCalls(): int
    {
        return $this->setupSolverCalls;
    }

    /**
     * Returns the time after which generation for one function asks no further query.
     *
     * A run that reaches it depends on the machine, so it only guards against excessive ones.
     *
     * @return int Number of seconds.
     */
    public function maxSeconds(): int
    {
        return $this->seconds;
    }
}
