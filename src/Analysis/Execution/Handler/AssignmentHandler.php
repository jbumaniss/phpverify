<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Compiler\Rule\CallResultRule;
use PHPVerify\Analysis\Compiler\Rule\UpdateValueRule;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;
use PHPVerify\Analysis\Execution\VariableEffectsInterface;

/**
 * Executes assignment, compound assignment, increment and decrement statements, and call statements.
 */
class AssignmentHandler implements StatementHandlerInterface, VariableEffectsInterface
{
    /**
     * Accepts update and call statements, leaving other expression statements to later handlers.
     *
     * @param Stmt $statement PHP statement node.
     * @return bool True for expression statements whose expression updates a variable or calls a function or static method.
     */
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Expression
            && (UpdateValueRule::isUpdate($statement->expr) || CallResultRule::isCall($statement->expr));
    }

    /**
     * Applies the statement's effects on the current path and requires its value to be safe, discarding the value.
     *
     * @param Stmt $statement Statement accepted by supports().
     * @param SymbolicStateData $state State before the statement.
     * @param ExecutionContextInterface $context Context for evaluation and obligations.
     * @return list<SymbolicStateData> Updated state; empty when the path reads an undefined variable.
     * @throws UnsupportedException For an unsupported update, target or call.
     */
    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        $evaluation = $statement instanceof Stmt\Expression ? $context->evaluateWithEffects($statement->expr, $state) : null;

        return $evaluation === null
            ? []
            : [$evaluation->state->withPath($context->obligations()->assumeSafe($evaluation->state->path, $evaluation->value))];
    }

    /**
     * Declares the variables the statement's expression updates.
     *
     * @param Stmt $statement Statement accepted by supports().
     * @param ExecutionContextInterface $context Context resolving expression effects.
     * @return list<string> Updated variable names.
     */
    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        return $statement instanceof Stmt\Expression ? $context->modifiedBy([$statement->expr]) : [];
    }
}
