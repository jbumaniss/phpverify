<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Data;

use PHPVerify\Generation\Expectation\ExpectationInterface;

/**
 * One call and its established outcome.
 */
final readonly class TestCaseData
{
    /**
     * @param InputData $input Concrete arguments.
     * @param ExpectationInterface $expectation Outcome.
     */
    public function __construct(public InputData $input, public ExpectationInterface $expectation) {}
}
