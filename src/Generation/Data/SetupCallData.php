<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Data;

use PHPVerify\Generation\Value\ValueInterface;

/**
 * One method call that brings an object into its state.
 */
final readonly class SetupCallData
{
    /**
     * @param string $method Method name as declared.
     * @param array<string, ValueInterface> $arguments Arguments by parameter name, in declaration order.
     */
    public function __construct(public string $method, public array $arguments) {}
}
