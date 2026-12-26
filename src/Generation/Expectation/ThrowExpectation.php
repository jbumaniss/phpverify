<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Expectation;

/**
 * The call throws an exception of a declared class.
 */
final readonly class ThrowExpectation implements ExpectationInterface
{
    /**
     * @param string $class Fully qualified class name without leading backslash.
     */
    public function __construct(public string $class) {}

    /** @inheritDoc */
    public function describe(): string
    {
        return "throws \\{$this->class}";
    }
}
