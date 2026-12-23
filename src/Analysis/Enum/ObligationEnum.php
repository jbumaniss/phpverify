<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Enum;

/**
 * Property every reachable return path must satisfy before postconditions are checked; cases are checked in declaration order.
 */
enum ObligationEnum
{
    case VariableInitialization;
    case IntegerSafety;
    case CalleePrecondition;
    case LoopInvariantInitialization;
    case LoopInvariantPreservation;
    case LoopTermination;
    case ReturnCoverage;
    case ContractDefinedness;

    /**
     * Returns the human-readable property name used in results.
     *
     * @return string Property description.
     */
    public function description(): string
    {
        return match ($this) {
            self::VariableInitialization => 'variable initialization',
            self::IntegerSafety => 'integer safety',
            self::CalleePrecondition => 'callee precondition',
            self::LoopInvariantInitialization => 'loop invariant initialization',
            self::LoopInvariantPreservation => 'loop invariant preservation',
            self::LoopTermination => 'termination',
            self::ReturnCoverage => 'complete return coverage',
            self::ContractDefinedness => 'contract well-definedness',
        };
    }
}
