<?php

declare(strict_types=1);

namespace PHPVerify\Solver;

interface Solver
{
    /**
     * @param array<string, string> $variables SMT symbol => sort
     */
    public function check(array $variables, string $formula): SolverResult;
}
