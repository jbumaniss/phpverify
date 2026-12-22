<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ReturnPointData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;

/**
 * Executes return statements that return a value.
 */
class ReturnHandler implements StatementHandlerInterface
{
    /**
     * Accepts return statements with an expression.
     *
     * @param Stmt $statement PHP statement node.
     * @return bool True for value-returning returns.
     */
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Return_ && $statement->expr !== null;
    }

    /**
     * Records the returned value on the current path and ends the path.
     *
     * @param Stmt $statement Return statement.
     * @param SymbolicStateData $state State before the return.
     * @param ExecutionContextInterface $context Context recording the return.
     * @return list<SymbolicStateData> Always empty.
     */
    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        $value = $context->evaluate($statement->expr, $state)?->requireSort($context->returnSort());
        if ($value !== null) {
            $context->addReturn(new ReturnPointData($context->obligations()->assumeSafe($state->path, $value), $value->withoutSafety()));
        }

        return [];
    }
}
