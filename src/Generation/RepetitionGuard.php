<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Generation\Data\ObjectStateData;
use PHPVerify\Generation\Exception\UnestablishedException;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Generation\Value\ArrayValue;
use PHPVerify\Generation\Value\ObjectValue;
use PHPVerify\Generation\Value\ScalarValue;
use PHPVerify\Generation\Value\ValueInterface;
use PHPVerify\Project\Data\VerifiedProjectData;
use PHPVerify\Verification\VerificationScope;

/**
 * Rejects inputs with which a loop that provably terminates may still run for longer than any test can wait.
 */
final readonly class RepetitionGuard
{
    /**
     * @param GenerationLimitsPolicy $limits Largest integer code with a loop is called with.
     */
    public function __construct(private GenerationLimitsPolicy $limits) {}

    /**
     * Rejects large integers where the called code, or a constructor creating an argument, has a loop.
     *
     * The method calls that prepare an argument were admitted when it was built.
     *
     * A `foreach` runs once per element of an array, so it needs no limit.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified function or constructor to call.
     * @param array<string, ValueInterface> $values Arguments by parameter name.
     * @param VerifiedProjectData $project Verified project.
     * @throws UnestablishedException When the call may take too long.
     */
    public function admit(Stmt\Function_|Stmt\ClassMethod $function, array $values, VerifiedProjectData $project): void
    {
        $limit = $this->limits->maxRepetitions();
        if ($this->exceeds($values, $limit) && $this->hasLoop($function, $project->scope)) {
            throw new UnestablishedException("the code has a loop, which integers beyond {$limit} may repeat for too long");
        }
        foreach ($values as $value) {
            $constructor = $value instanceof ObjectValue ? $value->type->model()->method('__construct') : null;
            if ($value instanceof ObjectValue && $constructor !== null) {
                $this->admit($constructor, $value->arguments, $project);
            }
        }
    }

    /**
     * Tells whether values, or the states of objects, contain an integer beyond a limit in either direction.
     *
     * @param array<int|string, ValueInterface> $values Values.
     * @param int $limit Limit.
     * @return bool True when one is larger.
     */
    private function exceeds(array $values, int $limit): bool
    {
        foreach ($values as $value) {
            $exceeds = match (true) {
                $value instanceof ScalarValue => is_int($value->value) && ($value->value > $limit || $value->value < -$limit),
                $value instanceof ArrayValue => $this->exceeds($value->elements, $limit),
                $value instanceof ObjectValue => $this->exceeds([...array_values($value->arguments), ...array_merge(...array_map(static fn (ObjectStateData $object): array => array_values($object->values), $value->objects))], $limit),
                default => false,
            };
            if ($exceeds) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tells whether a function or anything it calls has a loop other than `foreach`.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified function.
     * @param VerificationScope $scope Scope recording the callees.
     * @return bool True with a loop.
     */
    private function hasLoop(Stmt\Function_|Stmt\ClassMethod $function, VerificationScope $scope): bool
    {
        $finder = new NodeFinder();
        $pending = [$function];
        $seen = [];
        while ($pending !== []) {
            $current = array_pop($pending);
            if (isset($seen[spl_object_id($current)])) {
                continue;
            }
            $seen[spl_object_id($current)] = true;
            if ($finder->findFirst($current->stmts ?? [], static fn (Node $node): bool => $node instanceof Stmt\While_ || $node instanceof Stmt\Do_ || $node instanceof Stmt\For_) !== null) {
                return true;
            }
            array_push($pending, ...$scope->dependencies($current));
        }

        return false;
    }
}
