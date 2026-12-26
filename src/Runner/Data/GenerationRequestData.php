<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Data;

/**
 * Options of one test generation.
 */
final readonly class GenerationRequestData
{
    /**
     * @param RunRequestData $run Options shared with verification.
     * @param bool $check Whether to compare only, writing nothing.
     * @param list<string> $overwrite Test files that may be replaced although they were edited or not generated, relative to the working directory or absolute.
     */
    public function __construct(public RunRequestData $run, public bool $check = false, public array $overwrite = []) {}
}
