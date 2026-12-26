<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Expectation;

/**
 * What a call with concrete arguments is established to do.
 */
interface ExpectationInterface
{
    /**
     * Describes the expectation.
     *
     * @return string Description.
     */
    public function describe(): string;
}
