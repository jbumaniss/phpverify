<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Expectation;

use PHPVerify\Generation\Value\ValueInterface;

/**
 * The call returns, and its contract admits no other value than this one.
 */
final readonly class ReturnExpectation implements ExpectationInterface
{
    /**
     * @param ValueInterface $value Returned value.
     */
    public function __construct(public ValueInterface $value) {}

    /** @inheritDoc */
    public function describe(): string
    {
        return 'returns ' . $this->value->code();
    }
}
