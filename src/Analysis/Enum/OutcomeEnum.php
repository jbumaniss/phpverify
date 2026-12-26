<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Enum;

/**
 * How the expression ending one branch of a conditional expression gives the conditional's value.
 */
enum OutcomeEnum
{
    /** The expression is evaluated on the branch, and its value is the result. */
    case Value;

    /** The expression is evaluated on the branch, and its truth is the result. */
    case Truth;

    /** The decision has already evaluated the expression and established that it exists and is not null; its non-null value is the result. */
    case Present;
}
