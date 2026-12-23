<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;
use PHPVerify\Analysis\Execution\VariableEffectsInterface;
use PHPVerify\Analysis\Policy\VariablePolicy;

/**
 * Executes `unset()` of local variables, after which they are definitely uninitialized.
 */
class UnsetHandler implements StatementHandlerInterface, VariableEffectsInterface
{
    /**
     * @param VariablePolicy $variables Policy deciding which names are locals.
     */
    public function __construct(private readonly VariablePolicy $variables) {}

    /**
     * Accepts `unset()` whose every target is a statically named local variable.
     *
     * @param Stmt $statement PHP statement node.
     * @return bool True for unset statements of locals only.
     */
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Unset_ && count($this->targets($statement)) === count($statement->vars);
    }

    /**
     * Removes the targets; unsetting a variable that does not exist has no effect in PHP.
     *
     * @param Stmt $statement Statement accepted by supports().
     * @param SymbolicStateData $state State before the statement.
     * @param ExecutionContextInterface $context Unused context.
     * @return list<SymbolicStateData> State in which the targets are definitely uninitialized.
     */
    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        return [$state->withoutVariables($this->targets($statement))];
    }

    /**
     * Declares the removed variables.
     *
     * @param Stmt $statement Statement accepted by supports().
     * @param ExecutionContextInterface $context Unused context.
     * @return list<string> Removed variable names.
     */
    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        return $this->targets($statement);
    }

    /**
     * Lists the statically named local variables among the statement's targets.
     *
     * @param Stmt $statement Statement to inspect.
     * @return list<string> Variable names without the dollar sign.
     */
    private function targets(Stmt $statement): array
    {
        $names = [];
        foreach ($statement instanceof Stmt\Unset_ ? $statement->vars : [] as $target) {
            $name = $target instanceof Expr\Variable ? $target->name : null;
            if (is_string($name) && $this->variables->isLocal($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }
}
