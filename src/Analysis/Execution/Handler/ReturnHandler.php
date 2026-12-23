<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ReturnPointData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;
use PHPVerify\Analysis\Execution\VariableEffectsInterface;

/**
 * Executes return statements that return a value.
 */
class ReturnHandler implements StatementHandlerInterface, VariableEffectsInterface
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
        $evaluation = $context->evaluateWithEffects($statement->expr, $state);
        if ($evaluation !== null) {
            $value = $evaluation->value->convertTo($context->returnSort());
            $context->addReturn(new ReturnPointData($context->obligations()->assumeSafe($evaluation->state->path, $value), $value->withoutSafety(), $evaluation->state->heap));
        }

        return [];
    }

    /**
     * Declares that no path continues after a return, so no change reaches a later statement.
     *
     * @param Stmt $statement Statement accepted by supports().
     * @param ExecutionContextInterface $context Unused context.
     * @return list<string> Always empty.
     */
    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        return [];
    }
}
