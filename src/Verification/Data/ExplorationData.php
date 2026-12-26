<?php

declare(strict_types=1);

namespace PHPVerify\Verification\Data;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Execution\ProofObligationCollector;
use PHPVerify\Contract\Data\SignatureData;

/**
 * The symbolic paths of one function: every execution allowed by the preconditions follows one of them.
 *
 * The converse does not hold. Calls stand for whatever their contracts allow and loops for whatever their
 * invariants allow, and a loop body is explored once, so a path may be infeasible and covering every path covers
 * neither every execution nor every iteration count.
 */
final readonly class ExplorationData
{
    /**
     * @param SignatureData $signature Parameters, `this` included for instance methods.
     * @param array<string, string> $symbols SMT sort by name of every constant the conditions use.
     * @param string $precondition Boolean SMT condition of typed inputs that satisfy the preconditions.
     * @param list<ReturnPathData> $returns Paths that return.
     * @param list<ThrowPathData> $throws Paths that throw.
     * @param ProofObligationCollector $obligations Conditions whose violation leaves the function unverified.
     * @param HeapData|null $entry Object state at entry; null where none is modelled.
     * @param list<string> $abstractions Descriptions of what approximates the function's behaviour; empty when the paths are exact.
     * @param ExpressionData|null $result Free constant of the return type, which the admitted conditions constrain; null unless requested or when nothing is returned.
     * @param ExpressionData|null $constructed Object a constructor initializes, whose state is that of each path; null for other functions.
     */
    public function __construct(
        public SignatureData $signature,
        public array $symbols,
        public string $precondition,
        public array $returns,
        public array $throws,
        public ProofObligationCollector $obligations,
        public ?HeapData $entry,
        public array $abstractions,
        public ?ExpressionData $result = null,
        public ?ExpressionData $constructed = null,
    ) {}
}
