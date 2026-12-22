<?php

declare(strict_types=1);

namespace PHPVerify\Solver;

final readonly class SolverResult
{
    public function __construct(
        public SolverStatus $status,
        public ?string $model = null,
        public ?string $diagnostic = null,
    ) {}
}
