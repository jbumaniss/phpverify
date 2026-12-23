<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\Loop\LoopIteration;

/**
 * Executes for loops: the initializers run once, and the invariant holds before each evaluation of the condition.
 *
 * The step runs after the body and after every continue, before control returns to the head. Every condition
 * expression is evaluated, the last deciding; an empty condition always holds.
 */
class ForHandler extends AbstractLoopHandler
{
    /**
     * Accepts for loops.
     *
     * @param Stmt $statement PHP statement node.
     * @return bool True for for loops.
     */
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\For_;
    }

    /** @inheritDoc */
    protected function enter(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): ?SymbolicStateData
    {
        return $this->effects(self::loop($statement)->init, $state, $context);
    }

    /** @inheritDoc */
    protected function iterate(Stmt $statement, LoopIteration $iteration, ExecutionContextInterface $context): array
    {
        $loop = self::loop($statement);
        $branch = $this->condition($loop->cond, $iteration->head(), $context);
        if ($branch === null) {
            return [];
        }

        $body = $this->body($loop->stmts, $branch->whenTrue, $context);
        foreach ($body->continued as $state) {
            $stepped = $this->effects($loop->loop, $state, $context);
            if ($stepped !== null) {
                $iteration->back($stepped);
            }
        }

        return [...($branch->whenFalse === null ? [] : [$branch->whenFalse]), ...$body->broken];
    }

    /** @inheritDoc */
    protected function repeated(Stmt $statement): array
    {
        $loop = self::loop($statement);

        return [...$loop->cond, ...$loop->loop, ...$loop->stmts];
    }

    /**
     * Narrows a statement accepted by supports().
     *
     * @param Stmt $statement Statement accepted by supports().
     * @return Stmt\For_ The for loop.
     */
    private static function loop(Stmt $statement): Stmt\For_
    {
        return $statement instanceof Stmt\For_ ? $statement : throw new \LogicException('Expected a for loop.');
    }
}
