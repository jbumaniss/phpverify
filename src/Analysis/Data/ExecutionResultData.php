<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PHPVerify\Analysis\Execution\ProofObligationCollector;

/**
 * Outcome of exploring a function body.
 */
final readonly class ExecutionResultData
{
    /**
     * @param list<ReturnPointData> $returns Every reachable return.
     * @param ProofObligationCollector $obligations Conditions that must be unreachable.
     * @param list<ThrowPointData> $throws Every reachable exception leaving the function; required, so that none is dropped unnoticed.
     */
    public function __construct(
        public array $returns,
        public ProofObligationCollector $obligations,
        public array $throws,
    ) {}
}
