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
        $loop = self::loop($statement);
        $exits = [];
        foreach ($this->condition([$loop->cond], $iteration->head(), $context) as $branch) {
            $body = $this->body($loop->stmts, $branch->whenTrue, $context);
            array_map($iteration->back(...), $body->continued);
            $exits = [...$exits, ...$branch->exits(), ...$body->broken];
        }

        return $exits;
    }

    /** @inheritDoc */
    protected function repeated(Stmt $statement): array
    {
        $loop = self::loop($statement);

        return [$loop->cond, ...$loop->stmts];
    }

    /**
     * Narrows a statement accepted by supports().
     *
     * @param Stmt $statement Statement accepted by supports().
     * @return Stmt\While_ The while loop.
     */
    private static function loop(Stmt $statement): Stmt\While_
    {
        return $statement instanceof Stmt\While_ ? $statement : throw new \LogicException('Expected a while loop.');
    }
}
