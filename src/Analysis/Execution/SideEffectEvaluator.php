<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Scalar;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\Rule\UpdateValueRule;
use PHPVerify\Analysis\Data\EvaluationData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Data\UpdateScanData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Evaluates expressions containing assignments, compound assignments and increments in PHP evaluation order.
 *
 * Updates are reached only through operands their rules declare as unconditionally evaluated
 * (EvaluationOrderInterface). Each update is applied as an assignment whose value the expression compiler
 * computes, so arithmetic and overflow have a single implementation, and its result is bound for
 * UpdateValueRule. Expressions whose value would depend on PHP's operand fetch order are rejected.
 */
final class SideEffectEvaluator
{
    /**
     * @param ExpressionCompiler $compiler Program compiler: its rules declare evaluation order, its policies bound traversal and targets.
     * @param ExplorationBudget $budget Step budget each applied update spends.
     */
    public function __construct(
        private readonly ExpressionCompiler $compiler,
        private readonly ExplorationBudget $budget,
    ) {}

    /**
     * Applies the expression's updates to the state and compiles its value.
     *
     * @param Expr $expression Expression to evaluate.
     * @param SymbolicStateData $state State before evaluation.
     * @param ExecutionContextInterface $context Context compiling values and recording obligations.
     * @return EvaluationData|null State after the updates and the value, or null when the path reads an undefined variable.
     * @throws UnsupportedException For an unsupported or order-dependent update, or when a limit is exceeded.
     */
    public function evaluate(Expr $expression, SymbolicStateData $state, ExecutionContextInterface $context): ?EvaluationData
    {
        $scan = $this->scan($expression);
        $this->assertOrderIndependent($scan);

        $results = [];
        if (!$this->walk($expression, $scan, $state, $results, $context)) {
            return null;
        }

        $value = UpdateValueRule::isUpdate($expression)
            ? $state->variables[UpdateValueRule::resultName($expression)]
            : $context->evaluate($expression, $state);

        return $value === null ? null : new EvaluationData($state->withoutVariables($results), $value);
    }

    /**
     * Collects the update facts of an expression in one traversal bounded by maxExpressionNodes().
     *
     * @param Expr $expression Expression to scan.
     * @return UpdateScanData Update counts, variable occurrences and update targets.
     * @throws UnsupportedException When the node limit is exceeded or an update target is unsupported.
     */
    private function scan(Expr $expression): UpdateScanData
    {
        $nodes = 0;
        $updatesBelow = $occurrences = $targets = [];
        $this->visit($expression, $nodes, $updatesBelow, $occurrences, $targets);

        return new UpdateScanData($updatesBelow, $occurrences, $targets);
    }

    /**
     * Visits a node and its descendants, counting nodes, variable occurrences and updates.
     *
     * @param Node $node Node to visit.
     * @param int $nodes Nodes visited so far.
     * @param array<int, int> $updatesBelow Update count per node containing updates.
     * @param array<string, int> $occurrences Occurrences per variable name.
     * @param list<array{string, int}> $targets Target and own-expression occurrences per update.
     * @return int Number of updates in the node's subtree.
     * @throws UnsupportedException When the node limit is exceeded or an update target is unsupported.
     */
    private function visit(Node $node, int &$nodes, array &$updatesBelow, array &$occurrences, array &$targets): int
    {
        if (++$nodes > $this->compiler->limits()->maxExpressionNodes()) {
            throw new UnsupportedException('Symbolic expression node limit exceeded.');
        }

        if ($node instanceof Expr\Variable && is_string($node->name)) {
            $occurrences[$node->name] = ($occurrences[$node->name] ?? 0) + 1;
        }

        $target = UpdateValueRule::isUpdate($node) ? $this->target($node) : null;
        $before = $target === null ? 0 : $occurrences[$target] ?? 0;
        $updates = 0;
        foreach ($node->getSubNodeNames() as $name) {
            foreach (is_array($node->$name) ? $node->$name : [$node->$name] as $child) {
                if ($child instanceof Node) {
                    $updates += $this->visit($child, $nodes, $updatesBelow, $occurrences, $targets);
                }
            }
        }

        if ($target !== null) {
            $targets[] = [$target, $occurrences[$target] - $before - 1];
            ++$updates;
        }

        if ($updates > 0) {
            $updatesBelow[spl_object_id($node)] = $updates;
        }

        return $updates;
    }

    /**
     * Rejects expressions whose value would depend on when PHP fetches an updated variable.
     *
     * An updated variable may appear only as the update's target or inside the update's own assigned expression.
     *
     * @param UpdateScanData $scan Scanned expression.
     * @throws UnsupportedException When the expression is order-dependent.
     */
    private function assertOrderIndependent(UpdateScanData $scan): void
    {
        foreach ($scan->targets as [$target, $own]) {
            if ($scan->occurrences[$target] !== 1 + $own) {
                throw new UnsupportedException("Unsupported evaluation order: \${$target} is updated and used elsewhere in the same expression.");
            }
        }
    }

    /**
     * Applies the updates of a node in evaluation order, descending only into declared operands.
     *
     * @param Expr $node Node to evaluate.
     * @param UpdateScanData $scan Scanned expression.
     * @param SymbolicStateData $state State, advanced past each applied update.
     * @param list<string> $results Names of bound update results.
     * @param ExecutionContextInterface $context Evaluation context.
     * @return bool False when the path reads an undefined variable.
     * @throws UnsupportedException When an update lies outside the operands the node's rule declares.
     */
    private function walk(Expr $node, UpdateScanData $scan, SymbolicStateData &$state, array &$results, ExecutionContextInterface $context): bool
    {
        $updates = $scan->updatesIn($node);
        if ($updates === 0) {
            return true;
        }

        if (UpdateValueRule::isUpdate($node)) {
            $assigns = $node instanceof Expr\Assign || $node instanceof Expr\AssignOp;

            return (!$assigns || $this->walk($node->expr, $scan, $state, $results, $context))
                && $this->apply($node, $state, $results, $context);
        }

        $operands = $this->evaluationOrder($node);
        if (array_sum(array_map($scan->updatesIn(...), $operands)) !== $updates) {
            throw new UnsupportedException("Unsupported update in {$node->getType()}: its rule declares no unconditional evaluation of that operand.");
        }

        foreach ($operands as $operand) {
            if (!$this->walk($operand, $scan, $state, $results, $context)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns the unconditionally evaluated operands declared by the rule compiling a node.
     *
     * @param Expr $node Node containing updates.
     * @return list<Expr> Operands in evaluation order; empty when the rule declares none.
     * @throws UnsupportedException When no rule supports the node.
     */
    private function evaluationOrder(Expr $node): array
    {
        $rule = $this->compiler->ruleFor($node);

        return $rule instanceof EvaluationOrderInterface ? $rule->evaluationOrder($node) : [];
    }

    /**
     * Assigns the update's new value to its variable and binds the update's result.
     *
     * @param Expr $update Update node whose operands have been evaluated.
     * @param SymbolicStateData $state State, advanced past the update.
     * @param list<string> $results Names of bound update results.
     * @param ExecutionContextInterface $context Evaluation context.
     * @return bool False when the path reads an undefined variable.
     * @throws UnsupportedException For a reference or null-coalescing assignment, or when the step limit is exceeded.
     */
    private function apply(Expr $update, SymbolicStateData &$state, array &$results, ExecutionContextInterface $context): bool
    {
        $this->budget->spend();
        $target = $this->target($update);
        $assigned = match (true) {
            $update instanceof Expr\Assign => $update->expr,
            $update instanceof Expr\AssignOp => self::binary($update),
            $update instanceof Expr\PreInc, $update instanceof Expr\PostInc => new BinaryOp\Plus($update->var, new Scalar\Int_(1)),
            $update instanceof Expr\PreDec, $update instanceof Expr\PostDec => new BinaryOp\Minus($update->var, new Scalar\Int_(1)),
            default => throw new UnsupportedException('Unsupported update expression: ' . $update->getType()),
        };
        $previous = $state->variables[$target] ?? null;
        $value = $context->evaluate($assigned, $state);
        if ($value === null) {
            return false;
        }

        $result = $update instanceof Expr\PostInc || $update instanceof Expr\PostDec
            ? $previous ?? throw new \LogicException("Incremented variable \${$target} had no value.")
            : $value->withoutSafety();
        $results[] = UpdateValueRule::resultName($update);
        $state = $state
            ->withPath($context->obligations()->assumeSafe($state->path, $value))
            ->withVariable($target, $value->withoutSafety())
            ->withVariable(UpdateValueRule::resultName($update), $result);

        return true;
    }

    /**
     * Returns the local variable an update changes.
     *
     * @param Node $update Update node.
     * @return string Variable name without the dollar sign.
     * @throws UnsupportedException When the target is not an ordinary local variable.
     */
    private function target(Node $update): string
    {
        $var = $update->var ?? null;
        $name = $var instanceof Expr\Variable ? $var->name : null;

        return is_string($name) && $this->compiler->variables()->isLocal($name)
            ? $name
            : throw new UnsupportedException('Only assignments to local variables are supported.');
    }

    /**
     * Builds the binary operation a compound assignment applies to its variable.
     *
     * @param Expr\AssignOp $update Compound assignment.
     * @return BinaryOp Operation with the same operator over the variable and the assigned expression.
     * @throws UnsupportedException For ??=, which evaluates its operand conditionally.
     */
    private static function binary(Expr\AssignOp $update): BinaryOp
    {
        $class = BinaryOp::class . substr($update::class, strlen(Expr\AssignOp::class));

        return !$update instanceof Expr\AssignOp\Coalesce && is_a($class, BinaryOp::class, true)
            ? new $class($update->var, $update->expr)
            : throw new UnsupportedException('Unsupported update expression: ' . $update->getType());
    }
}
