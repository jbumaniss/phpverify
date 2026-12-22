<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;
use PHPVerify\Analysis\Policy\VariablePolicy;

/**
 * Executes plain assignment statements to local variables.
 */
class AssignmentHandler implements StatementHandlerInterface
{
    /**
     * @param VariablePolicy $policy Policy deciding which names may be assigned.
     */
    public function __construct(private readonly VariablePolicy $policy) {}

    /**
     * Accepts assignment statements, leaving other expression statements to later handlers.
     *
     * @param Stmt $statement PHP statement node.
     * @return bool True for expression statements whose expression is a plain assignment.
     */
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Expression && $statement->expr instanceof Expr\Assign;
    }

    /**
     * Binds the variable on the current path after recording the value's safety obligation.
     *
     * @param Stmt $statement Assignment statement accepted by supports().
     * @param SymbolicStateData $state State before the assignment.
     * @param ExecutionContextInterface $context Context for evaluation and obligations.
     * @return list<SymbolicStateData> Updated state; empty when the value reads an undefined variable.
     * @throws UnsupportedException For a target that is not a local variable.
     */
    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        $assignment = $this->assignment($statement);
        $value = $context->evaluate($assignment->expr, $state);
        if ($value === null) {
            return [];
        }

        $this->assertWithinSize($value, $context);

        return [$state
            ->withPath($context->obligations()->assumeSafe($state->path, $value))
            ->withVariable($this->target($assignment), $value->withoutSafety())];
    }

    /**
     * Returns the plain assignment of a statement accepted by supports().
     *
     * @param Stmt $statement Assignment statement.
     * @return Expr\Assign Plain assignment.
     * @throws \LogicException When called with a statement supports() rejects.
     */
    private function assignment(Stmt $statement): Expr\Assign
    {
        return $this->supports($statement)
            ? $statement->expr
            : throw new \LogicException('Statement is not a plain assignment.');
    }

    /**
     * Returns the local variable targeted by an assignment.
     *
     * @param Expr\Assign $assignment Plain assignment.
     * @return string Variable name without the dollar sign.
     * @throws UnsupportedException When the target is not an ordinary local variable.
     */
    protected function target(Expr\Assign $assignment): string
    {
        $name = $assignment->var instanceof Expr\Variable ? $assignment->var->name : null;

        return is_string($name) && $this->policy->isLocal($name)
            ? $name
            : throw new UnsupportedException('Only assignments to local variables are supported.');
    }

    /**
     * Rejects values whose symbolic term exceeds the configured size limit.
     *
     * @param ExpressionData $value Assigned value.
     * @param ExecutionContextInterface $context Context providing the limits.
     * @throws UnsupportedException When the term is too large.
     */
    private function assertWithinSize(ExpressionData $value, ExecutionContextInterface $context): void
    {
        if (strlen($value->term) > $context->limits()->maxTermLength()) {
            throw new UnsupportedException('Symbolic expression size limit exceeded.');
        }
    }
}
