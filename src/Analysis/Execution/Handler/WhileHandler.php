<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\Loop\LoopIteration;

/**
 * Executes while loops: the invariant holds before each evaluation of the condition.
 */
class WhileHandler extends AbstractLoopHandler
{
    /**
     * Accepts while loops.
     *
     * @param Stmt $statement PHP statement node.
     * @return bool True for while loops.
     */
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\While_;
    }

    /** @inheritDoc */
    protected function iterate(Stmt $statement, LoopIteration $iteration, ExecutionContextInterface $context): array
    {
        $statement instanceof Stmt\While_ || throw new \LogicException('Expected a while loop.');
        $branch = $this->condition([$statement->cond], $iteration->head(), $context);
        if ($branch === null) {
            return [];
        }

        $body = $this->body($statement->stmts, $branch->whenTrue, $context);
        array_map($iteration->back(...), $body->continued);

        return [...($branch->whenFalse === null ? [] : [$branch->whenFalse]), ...$body->broken];
    }

    /** @inheritDoc */
    protected function repeated(Stmt $statement): array
    {
        $statement instanceof Stmt\While_ || throw new \LogicException('Expected a while loop.');

        return [$statement->cond, ...$statement->stmts];
    }
}
