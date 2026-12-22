<?php

declare(strict_types=1);

namespace PHPVerify\Solver;

enum SolverStatus: string
{
    case Satisfiable = 'sat';
    case Unsatisfiable = 'unsat';
    case Unknown = 'unknown';
}
