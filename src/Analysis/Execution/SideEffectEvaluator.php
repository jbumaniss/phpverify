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
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Data\UpdateScanData;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Exception\UndefinedVariableException;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Evaluates expressions containing assignments, compound assignments and increments in PHP evaluation order.
 *
 * Updates are reached only through operands their rules declare as unconditionally evaluated
 * (EvaluationOrderInterface). Each update is applied as an assignment whose value the expression compiler
 * computes, so arithmetic and overflow have a single implementation, and its result is bound for
 * UpdateValueRule. Expressions whose value would depend on PHP's operand fetch order are rejected.
 * Side-effect-free evaluation goes through the compiler's validated entry point instead.
 */
final class SideEffectEvaluator
{
    /**
     * @param ExpressionCompiler $compiler Program compiler: scans and compiles expressions, its rules declare evaluation order and its policies bound targets.
     * @param ExplorationBudget $budget Step budget each applied update spends.
     */
    public function __construct(
        private readonly ExpressionCompiler $compiler,
        private readonly ExplorationBudget $budget,
    ) {}

    /**
     * Compiles an expression that must not change variables, recording a read of an undefined variable.
     *
     * @param Expr $expression Expression to compile.
     * @param SymbolicStateData $state State providing variables and the path condition.
     * @param ProofObligationCollector $obligations Collector receiving initialization obligations.
     * @return ExpressionData|null Compiled expression, or null when the path reads an undefined variable.
     * @throws UnsupportedException When the expression contains an update, or exceeds a limit or the supported subset.
     */
    public function evaluateWithoutEffects(Expr $expression, SymbolicStateData $state, ProofObligationCollector $obligations): ?ExpressionData
    {
        return $this->guarded(fn (): ExpressionData => $this->compiler->compileSideEffectFree($expression, $state->variables), $state, $obligations);
    }

    /**
     * Applies the expression's updates to the state and compiles its value.
     *
     * @param Expr $expression Expression to evaluate.
     * @param SymbolicStateData $state State before evaluation.
     * @param ProofObligationCollector $obligations Collector receiving safety and initialization obligations.
     * @return EvaluationData|null State after the updates and the value, or null when the path reads an undefined variable.
     * @throws UnsupportedException For an unsupported or order-dependent update, or when a limit is exceeded.
     */
    public function evaluate(Expr $expression, SymbolicStateData $state, ProofObligationCollector $obligations): ?EvaluationData
    {
        $scan = $this->compiler->scan($expression);
        $this->assertOrderIndependent($scan);

        $results = [];
        if (!$this->walk($expression, $scan, $state, $results, $obligations)) {
            return null;
        }

        $value = UpdateValueRule::isUpdate($expression)
            ? $state->variables[UpdateValueRule::resultName($expression)]
            : $this->compileScanned($expression, $state, $obligations);

        return $value === null ? null : new EvaluationData($state->withoutVariables($results), $value);
    }

    /**
     * Compiles part of an expression already validated by evaluate()'s scan; update results are bound in the state.
     *
     * @param Expr $expression Scanned expression or sub-expression.
     * @param SymbolicStateData $state State binding variables and update results.
     * @param ProofObligationCollector $obligations Collector receiving initialization obligations.
     * @return ExpressionData|null Compiled expression, or null when the path reads an undefined variable.
     */
    private function compileScanned(Expr $expression, SymbolicStateData $state, ProofObligationCollector $obligations): ?ExpressionData
    {
        return $this->guarded(fn (): ExpressionData => $this->compiler->compile($expression, $state->variables), $state, $obligations);
    }

    /**
     * Runs a compilation, turning a read of an undefined variable into an initialization obligation on the path.
     *
     * @param \Closure(): ExpressionData $compilation Compilation to run.
     * @param SymbolicStateData $state State whose path reaches the read.
     * @param ProofObligationCollector $obligations Collector receiving the obligation.
     * @return ExpressionData|null Compiled expression, or null when an undefined variable is read.
     */
    private function guarded(\Closure $compilation, SymbolicStateData $state, ProofObligationCollector $obligations): ?ExpressionData
    {
        try {
            return $compilation();
        } catch (UndefinedVariableException) {
            $obligations->add(ObligationEnum::VariableInitialization, $state->path);

            return null;
        }
    }

    /**
     * Rejects expressions whose value would depend on when PHP fetches an updated variable.
     *
     * An updated variable may appear only as the update's target or inside the update's own assigned expression.
     * Updates of other targets are rejected when applied.
     *
     * @param UpdateScanData $scan Scanned expression.
     * @throws UnsupportedException When the expression is order-dependent.
     */
    private function assertOrderIndependent(UpdateScanData $scan): void
    {
        foreach ($scan->updates as [, $target, $own]) {
            if ($target !== null && $scan->occurrences[$target] !== 1 + $own) {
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
     * @param ProofObligationCollector $obligations Collector receiving safety and initialization obligations.
     * @return bool False when the path reads an undefined variable.
     * @throws UnsupportedException When an update lies outside the operands the node's rule declares.
     */
    private function walk(Expr $node, UpdateScanData $scan, SymbolicStateData &$state, array &$results, ProofObligationCollector $obligations): bool
    {
        $updates = $scan->updatesIn($node);
        if ($updates === 0) {
            return true;
        }

        if (UpdateValueRule::isUpdate($node)) {
            $assigns = $node instanceof Expr\Assign || $node instanceof Expr\AssignOp;

            return (!$assigns || $this->walk($node->expr, $scan, $state, $results, $obligations))
                && $this->apply($node, $state, $results, $obligations);
        }

        $operands = $this->evaluationOrder($node);
        if (array_sum(array_map($scan->updatesIn(...), $operands)) !== $updates) {
            throw new UnsupportedException("Unsupported update in {$node->getType()}: its rule declares no unconditional evaluation of that operand.");
        }

        foreach ($operands as $operand) {
            if (!$this->walk($operand, $scan, $state, $results, $obligations)) {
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
     * @param ProofObligationCollector $obligations Collector receiving safety and initialization obligations.
     * @return bool False when the path reads an undefined variable.
     * @throws UnsupportedException For a reference or null-coalescing assignment, or when the step limit is exceeded.
     */
    private function apply(Expr $update, SymbolicStateData &$state, array &$results, ProofObligationCollector $obligations): bool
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
        $value = $this->compileScanned($assigned, $state, $obligations);
        if ($value === null) {
            return false;
        }

        $result = $update instanceof Expr\PostInc || $update instanceof Expr\PostDec
            ? $previous ?? throw new \LogicException("Incremented variable \${$target} had no value.")
            : $value->withoutSafety();
        $results[] = UpdateValueRule::resultName($update);
        $state = $state
            ->withPath($obligations->assumeSafe($state->path, $value))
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
