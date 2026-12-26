<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;
use PHPVerify\Analysis\Execution\VariableEffectsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Executes if/elseif/else, giving each branch its own copy of the variable state.
 */
class IfHandler implements StatementHandlerInterface, VariableEffectsInterface
{
    /**
     * Accepts if statements.
     *
     * @param Stmt $statement PHP statement node.
     * @return bool True for if statements.
     */
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\If_;
    }

    /**
     * Executes each branch under its condition and the negation of earlier conditions.
     *
     * @param Stmt $statement If statement.
     * @param SymbolicStateData $state State before the first condition.
     * @param ExecutionContextInterface $context Context for evaluation and nested statements.
     * @return list<SymbolicStateData> States leaving all branches without returning.
     */
    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        $states = [];
        $remaining = [$state];
        foreach ([$statement, ...$statement->elseifs] as $branch) {
            $failed = [];
            foreach ($remaining as $before) {
                foreach ($context->evaluations($branch->cond, $before) as $evaluation) {
                    $condition = $evaluation->value->requireSort(SortEnum::Bool);
                    $evaluated = $evaluation->state->withPath($context->obligations()->assumeSafe($evaluation->state->path, $condition));
                    $context->size()->reserve(...($states === [] ? [] : [$evaluated->path, $condition->term]));
                    $states = [...$states, ...$context->walk($branch->stmts, [$evaluated->assuming($condition->term)])];
                    $failed[] = $evaluated->assuming(SmtBuilder::not($condition->term));
                }
            }
            $remaining = $failed;
        }

        return [...$states, ...$context->walk($statement->else?->stmts ?? [], $remaining)];
    }

    /**
     * Declares the variables any condition or branch may change.
     *
     * @param Stmt $statement Statement accepted by supports().
     * @param ExecutionContextInterface $context Context resolving nested statements and expressions.
     * @return list<string> Changed variable names.
     */
    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        if (!$statement instanceof Stmt\If_) {
            return [];
        }

        $parts = [];
        foreach ([$statement, ...$statement->elseifs] as $branch) {
            $parts = [...$parts, $branch->cond, ...$branch->stmts];
        }

        return $context->modifiedBy([...$parts, ...($statement->else?->stmts ?? [])]);
    }
}
