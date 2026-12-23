<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Enum;

/**
 * Statement leaving the remaining body of an enclosing loop.
 */
enum JumpEnum
{
    case Break;
    case Continue;
}
