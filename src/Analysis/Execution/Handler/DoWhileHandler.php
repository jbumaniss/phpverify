<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\Loop\LoopIteration;

/**
 * Executes do-while loops: the invariant holds before each execution of the body, which runs before the condition.
 *
 * The end of the body and every continue lead to the condition; when it holds, control returns to the head.
 */
class DoWhileHandler extends AbstractLoopHandler
{
    /**
     * Accepts do-while loops.
     *
     * @param Stmt $statement PHP statement node.
     * @return bool True for do-while loops.
     */
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Do_;
    }

    /** @inheritDoc */
    protected function iterate(Stmt $statement, LoopIteration $iteration, ExecutionContextInterface $context): array
    {
        $loop = self::loop($statement);
        $body = $this->body($loop->stmts, $iteration->head(), $context);
        $exits = $body->broken;
        foreach ($body->continued as $state) {
            $branch = $this->condition([$loop->cond], $state, $context);
            if ($branch !== null) {
                $iteration->back($branch->whenTrue);
                $exits = [...$exits, ...($branch->whenFalse === null ? [] : [$branch->whenFalse])];
            }
        }

        return $exits;
    }

    /** @inheritDoc */
    protected function repeated(Stmt $statement): array
    {
        $loop = self::loop($statement);

        return [...$loop->stmts, $loop->cond];
    }

    /**
     * Narrows a statement accepted by supports().
     *
     * @param Stmt $statement Statement accepted by supports().
     * @return Stmt\Do_ The do-while loop.
     */
    private static function loop(Stmt $statement): Stmt\Do_
    {
        return $statement instanceof Stmt\Do_ ? $statement : throw new \LogicException('Expected a do-while loop.');
    }
}
