<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;
use PHPVerify\Analysis\Execution\VariableEffectsInterface;

/**
 * Executes throw statements as the throw expressions they are, which PHP evaluates alike wherever they occur.
 */
class ThrowHandler implements StatementHandlerInterface, VariableEffectsInterface
{
    /**
     * Accepts statements that only throw.
     *
     * @param Stmt $statement PHP statement node.
     * @return bool True for throw statements.
     */
    public function supports(Stmt $statement): bool
    {
        return $this->thrown($statement) !== null;
    }

    /**
     * Completes the current path with the exception, keeping every effect of evaluating it.
     *
     * @param Stmt $statement Throw statement.
     * @param SymbolicStateData $state State before the statement.
     * @param ExecutionContextInterface $context Context receiving the completion.
     * @return list<SymbolicStateData> Always empty.
     * @throws UnsupportedException When the thrown value is not a supported exception.
     */
    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        $expression = $this->thrown($statement) ?? throw new \LogicException('Expected a throw statement.');

        return $context->evaluations($expression, $state) === [] ? [] : throw new \LogicException('A throw statement completed normally.');
    }

    /**
     * Declares the variables evaluating the exception changes, which a handler of the exception may read.
     *
     * @param Stmt $statement Statement accepted by supports().
     * @param ExecutionContextInterface $context Context resolving expression effects.
     * @return list<string> Changed variable names.
     */
    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        $expression = $this->thrown($statement);

        return $expression === null ? [] : $context->modifiedBy([$expression]);
    }

    /**
     * Returns the throw expression of a statement.
     *
     * @param Stmt $statement PHP statement node.
     * @return Expr|null Throw expression; null for other statements.
     */
    private function thrown(Stmt $statement): ?Expr
    {
        return $statement instanceof Stmt\Expression && $statement->expr instanceof Expr\Throw_ ? $statement->expr : null;
    }
}
