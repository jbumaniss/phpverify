<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Enum;

/**
 * Property that every reachable path must satisfy before contracts are checked; cases are checked in declaration order.
 */
enum ObligationEnum
{
    case VariableInitialization;
    case IntegerSafety;
    case ReturnCoverage;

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
            self::ReturnCoverage => 'complete return coverage',
        };
    }
}
