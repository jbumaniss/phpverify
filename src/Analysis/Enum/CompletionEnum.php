<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Enum;

/**
 * Way in which PHP leaves a statement other than by reaching its end.
 *
 * Unsupported operations and undecided solver results are never completions, so no handler can intercept them.
 */
enum CompletionEnum
{
    case Return;
    case Throw;
    case Break;
    case Continue;
}
