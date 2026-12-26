<?php

declare(strict_types=1);

namespace PHPVerify\Contract\Enum;

/**
 * Role of a contract attribute.
 */
enum ContractKindEnum
{
    case Requires;
    case Ensures;
    case Modifies;
    case Invariant;
    case Throws;
}
