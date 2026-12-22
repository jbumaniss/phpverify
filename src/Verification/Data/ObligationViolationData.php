<?php

declare(strict_types=1);

namespace PHPVerify\Verification\Data;

use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Solver\SolverResult;

/**
 * A proof obligation that could not be shown unreachable.
 */
final readonly class ObligationViolationData
{
    /**
     * @param ObligationEnum $obligation Property that could not be established.
     * @param SolverResult $result Solver outcome, possibly with a counterexample.
     */
    public function __construct(
        public ObligationEnum $obligation,
        public SolverResult $result,
    ) {}
}
