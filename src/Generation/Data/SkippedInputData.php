<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Data;

/**
 * An input for which no reliable expectation was established.
 */
final readonly class SkippedInputData
{
    /**
     * @param InputData $input Concrete arguments.
     * @param string $reason Why no test case results.
     */
    public function __construct(public InputData $input, public string $reason) {}
}
