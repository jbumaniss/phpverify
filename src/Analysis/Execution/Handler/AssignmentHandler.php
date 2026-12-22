<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\SideEffectEvaluator;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;

/**
 * Executes assignment, compound assignment, increment and decrement statements.
 */
class AssignmentHandler implements StatementHandlerInterface
{
    /**
     * Accepts update statements, leaving other expression statements to later handlers.
     *
     * @param Stmt $statement PHP statement node.
     * @return bool True for expression statements whose expression updates a variable.
     */
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Expression && SideEffectEvaluator::isUpdate($statement->expr);
    }

    /**
     * Applies the statement's updates on the current path, discarding the expression's value.
     *
     * @param Stmt $statement Update statement accepted by supports().
     * @param SymbolicStateData $state State before the statement.
     * @param ExecutionContextInterface $context Context for evaluation and obligations.
     * @return list<SymbolicStateData> Updated state; empty when the path reads an undefined variable.
     * @throws UnsupportedException For an unsupported update or target.
     */
    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        $evaluation = $statement instanceof Stmt\Expression ? $context->evaluateWithEffects($statement->expr, $state) : null;

        return $evaluation === null ? [] : [$evaluation->state];
    }
}
