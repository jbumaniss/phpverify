<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;
use PHPVerify\Analysis\Execution\VariableEffectsInterface;

/**
 * Executes empty statements.
 */
class NopHandler implements StatementHandlerInterface, VariableEffectsInterface
{
    /**
     * Accepts empty statements.
     *
     * @param Stmt $statement PHP statement node.
     * @return bool True for empty statements.
     */
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Nop;
    }

    /**
     * Leaves the state unchanged.
     *
     * @param Stmt $statement Empty statement.
     * @param SymbolicStateData $state State before the statement.
     * @param ExecutionContextInterface $context Unused context.
     * @return list<SymbolicStateData> The unchanged state.
     */
    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        return [$state];
    }

    /**
     * Declares that an empty statement changes no variable.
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
