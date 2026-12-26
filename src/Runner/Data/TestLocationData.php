<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Data;

/**
 * Where generated tests are kept.
 */
final readonly class TestLocationData
{
    /**
     * @param string $path Directory, relative to the working directory or absolute.
     * @param string $namespace Namespace of the directory without surrounding backslashes; empty for the global one.
     */
    public function __construct(public string $path, public string $namespace) {}
}
