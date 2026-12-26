<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ConditionBranchData;
use PHPVerify\Analysis\Data\LoopBodyData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\Loop\LoopIteration;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;
use PHPVerify\Analysis\Execution\VariableEffectsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Executes a loop through its invariant: checks it on entry, explores one arbitrary iteration and continues after the loop with every exit.
 *
 * Subclasses define which parts repeat and the order in which condition, body and step run.
 */
abstract class AbstractLoopHandler implements StatementHandlerInterface, VariableEffectsInterface
{
    /**
     * Abstracts the loop by its invariant on every state entering it.
     *
     * @param Stmt $statement Loop statement accepted by supports().
     * @param SymbolicStateData $state State before the loop.
     * @param ExecutionContextInterface $context Context for evaluation, nesting and obligations.
     * @return list<SymbolicStateData> States after the loop: failed conditions and breaks.
     * @throws UnsupportedException When the loop, its annotations or a modified variable's type are unsupported.
     */
    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        $exits = [];
        foreach ($this->enter($statement, $state, $context) as $entry) {
            $iteration = LoopIteration::begin($statement, $entry, $this->modified($statement, $context), $context);
            $exits = [...$exits, ...($iteration === null ? [] : $this->iterate($statement, $iteration, $context))];
        }

        return $exits;
    }

    /**
     * Declares the variables the loop may change: those of its initial expressions and of its repeated parts.
     *
     * @param Stmt $statement Loop statement accepted by supports().
     * @param ExecutionContextInterface $context Context resolving nested statements and expressions.
     * @return list<string> Changed variable names.
     */
    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        return $context->modifiedBy([...$this->initial($statement), ...$this->repeated($statement)]);
    }

    /**
     * Runs what precedes the first arrival at the loop head: the initial expressions, in order.
     *
     * @param Stmt $statement Loop statement.
     * @param SymbolicStateData $state State before the loop.
     * @param ExecutionContextInterface $context Context for evaluation.
     * @return list<SymbolicStateData> States at the first arrival at the head, one per path of the initial expressions.
     */
    protected function enter(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        return $this->effects($this->initial($statement), $state, $context);
    }

    /**
     * Lists the expressions evaluated once before the first arrival at the loop head.
     *
     * @param Stmt $statement Loop statement.
     * @return list<Expr> Initial expressions; none by default.
     */
    protected function initial(Stmt $statement): array
    {
        return [];
    }

    /**
     * Explores one arbitrary iteration from the head, checking each edge back to the head.
     *
     * @param Stmt $statement Loop statement.
     * @param LoopIteration $iteration Abstracted loop.
     * @param ExecutionContextInterface $context Context for evaluation, nesting and obligations.
     * @return list<SymbolicStateData> States leaving the loop.
     */
    abstract protected function iterate(Stmt $statement, LoopIteration $iteration, ExecutionContextInterface $context): array;

    /**
     * Lists the parts of the loop that run on every iteration.
     *
     * @param Stmt $statement Loop statement.
     * @return list<Node> Conditions, steps and body statements.
     */
    abstract protected function repeated(Stmt $statement): array;

    /**
     * Lists the variables the repeated parts may change, as their handlers declare, including inside nested loops and branches.
     *
     * @param Stmt $statement Loop statement.
     * @param ExecutionContextInterface $context Context resolving nested statements and expressions.
     * @return list<string> Variable names without the dollar sign.
     * @throws UnsupportedException When a repeated statement's handler declares no variable effects.
     */
    protected function modified(Stmt $statement, ExecutionContextInterface $context): array
    {
        return $context->modifiedBy($this->repeated($statement));
    }

    /**
     * Evaluates a loop condition: every expression in order, the last deciding; an empty list always holds.
     *
     * @param list<Expr> $conditions Condition expressions.
     * @param SymbolicStateData $state State before the condition.
     * @param ExecutionContextInterface $context Context for evaluation.
     * @return list<ConditionBranchData> For each path through the condition, the states of both outcomes with its effects applied.
     * @throws UnsupportedException When the deciding expression is not Boolean or an effect is unsupported.
     */
    protected function condition(array $conditions, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        $deciding = array_pop($conditions);
        $states = $this->effects($conditions, $state, $context);
        if ($deciding === null) {
            return array_map(static fn (SymbolicStateData $state): ConditionBranchData => new ConditionBranchData($state, null), $states);
        }

        $branches = [];
        foreach ($states as $before) {
            foreach ($context->evaluations($deciding, $before) as $evaluation) {
                $condition = $evaluation->value->requireSort(SortEnum::Bool);
                $evaluated = $evaluation->state->withPath($context->obligations()->assumeSafe($evaluation->state->path, $condition));
                $branches[] = new ConditionBranchData($evaluated->assuming($condition->term), $evaluated->assuming(SmtBuilder::not($condition->term)));
            }
        }

        return $branches;
    }

    /**
     * Evaluates expressions in order for their effects, requiring each value to be safe and discarding it.
     *
     * @param list<Expr> $expressions Expressions such as initializers and steps.
     * @param SymbolicStateData $state State before the first expression.
     * @param ExecutionContextInterface $context Context for evaluation.
     * @return list<SymbolicStateData> States after the last expression, one per path completing normally.
     */
    protected function effects(array $expressions, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        $states = [$state];
        foreach ($expressions as $expression) {
            $after = [];
            foreach ($states as $before) {
                foreach ($context->evaluations($expression, $before) as $evaluation) {
                    $after[] = $evaluation->state->withPath($context->obligations()->assumeSafe($evaluation->state->path, $evaluation->value));
                }
            }
            $states = $after;
        }

        return $states;
    }

    /**
     * Executes the loop body as the innermost loop.
     *
     * @param list<Stmt> $statements Body statements.
     * @param SymbolicStateData $state State entering the body.
     * @param ExecutionContextInterface $context Context for nesting.
     * @return LoopBodyData States continuing with the next iteration and states leaving by break.
     */
    protected function body(array $statements, SymbolicStateData $state, ExecutionContextInterface $context): LoopBodyData
    {
        return $context->loops()->body(static fn (): array => $context->walk($statements, [$state]));
    }
}
