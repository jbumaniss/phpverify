<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Scalar;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Data\EvaluationData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Policy\VariablePolicy;

/**
 * Evaluates expressions containing assignments, compound assignments and increments in PHP evaluation order.
 *
 * Each update is applied to the state as an assignment whose value the expression compiler computes, so
 * arithmetic and overflow have a single implementation. Expressions whose result would depend on PHP's
 * operand fetch order are rejected.
 */
final class SideEffectEvaluator
{
    /** PHP variable names cannot contain this character, so temporaries never shadow program variables. */
    private const string TEMPORARY_PREFIX = '#';

    private readonly NodeFinder $finder;

    /**
     * @param VariablePolicy $variables Policy deciding which variables may be updated.
     */
    public function __construct(private readonly VariablePolicy $variables)
    {
        $this->finder = new NodeFinder();
    }

    /**
     * Tells whether an expression contains a variable update.
     *
     * @param Expr $expression Expression to inspect.
     * @return bool True when evaluating the expression changes a variable.
     */
    public function hasUpdates(Expr $expression): bool
    {
        return $this->updates($expression) !== [];
    }

    /**
     * Applies the expression's updates to the state and compiles its value.
     *
     * @param Expr $expression Expression to evaluate.
     * @param SymbolicStateData $state State before evaluation.
     * @param ExecutionContextInterface $context Context compiling update-free expressions and recording obligations.
     * @return EvaluationData|null State after the updates and the value, or null when the path reads an undefined variable.
     * @throws UnsupportedException For an unsupported update or an order-dependent expression.
     */
    public function evaluate(Expr $expression, SymbolicStateData $state, ExecutionContextInterface $context): ?EvaluationData
    {
        if (!$this->hasUpdates($expression)) {
            $value = $context->evaluate($expression, $state);

            return $value === null ? null : new EvaluationData($state, $value);
        }

        $this->assertOrderIndependent($expression);
        $temporaries = [];
        $lowered = $this->lower($expression, $state, $temporaries, $context);
        $value = $lowered instanceof Expr ? $context->evaluate($lowered, $state) : null;

        return $value === null ? null : new EvaluationData($state->withoutVariables($temporaries), $value);
    }

    /**
     * Copies a node, replacing each update by a temporary bound to its result.
     *
     * @param Node $node Node to lower.
     * @param SymbolicStateData $state State, advanced past each applied update.
     * @param list<string> $temporaries Names of bound temporaries.
     * @param ExecutionContextInterface $context Evaluation context.
     * @return Node|null Lowered copy, or null when the path reads an undefined variable.
     */
    private function lower(Node $node, SymbolicStateData &$state, array &$temporaries, ExecutionContextInterface $context): ?Node
    {
        if (self::isUpdate($node)) {
            return $this->apply($node, $state, $temporaries, $context);
        }

        $copy = clone $node;
        foreach ($copy->getSubNodeNames() as $name) {
            $child = $copy->$name;
            if ($child instanceof Node) {
                $child = $this->lower($child, $state, $temporaries, $context);
                if ($child === null) {
                    return null;
                }
            } elseif (is_array($child)) {
                foreach ($child as $key => $item) {
                    if ($item instanceof Node) {
                        $child[$key] = $this->lower($item, $state, $temporaries, $context);
                        if ($child[$key] === null) {
                            return null;
                        }
                    }
                }
            }

            $copy->$name = $child;
        }

        return $copy;
    }

    /**
     * Assigns the update's new value to its variable and binds a temporary to the update's result.
     *
     * @param Expr $update Update node.
     * @param SymbolicStateData $state State, advanced past the update.
     * @param list<string> $temporaries Names of bound temporaries.
     * @param ExecutionContextInterface $context Evaluation context.
     * @return Expr\Variable|null Temporary holding the result, or null when the path reads an undefined variable.
     * @throws UnsupportedException For a reference assignment, null-coalescing assignment or unsupported target.
     */
    private function apply(Expr $update, SymbolicStateData &$state, array &$temporaries, ExecutionContextInterface $context): ?Expr\Variable
    {
        $target = $this->target($update);
        $variable = new Expr\Variable($target);
        $operand = null;
        if ($update instanceof Expr\Assign || $update instanceof Expr\AssignOp) {
            $operand = $this->lower($update->expr, $state, $temporaries, $context);
            if (!$operand instanceof Expr) {
                return null;
            }
        }

        $assigned = match (true) {
            $update instanceof Expr\Assign => $operand,
            $update instanceof Expr\AssignOp => self::binary($update, $variable, $operand),
            $update instanceof Expr\PreInc, $update instanceof Expr\PostInc => new BinaryOp\Plus($variable, new Scalar\Int_(1)),
            $update instanceof Expr\PreDec, $update instanceof Expr\PostDec => new BinaryOp\Minus($variable, new Scalar\Int_(1)),
            default => throw new UnsupportedException('Unsupported update expression: ' . $update->getType()),
        };
        $previous = $state->variables[$target] ?? null;
        $value = $context->evaluate($assigned, $state);
        if ($value === null) {
            return null;
        }

        $state = $state
            ->withPath($context->obligations()->assumeSafe($state->path, $value))
            ->withVariable($target, $value->withoutSafety());
        $result = $update instanceof Expr\PostInc || $update instanceof Expr\PostDec
            ? $previous ?? throw new \LogicException("Incremented variable \${$target} had no value.")
            : $value->withoutSafety();
        $temporary = self::TEMPORARY_PREFIX . count($temporaries);
        $temporaries[] = $temporary;
        $state = $state->withVariable($temporary, $result);

        return new Expr\Variable($temporary);
    }

    /**
     * Rejects expressions whose value would depend on when PHP fetches an updated variable.
     *
     * An updated variable may appear only as the update's target or inside the update's own assigned
     * expression, and updates may not occur in operands that are evaluated conditionally.
     *
     * @param Expr $expression Expression containing updates.
     * @throws UnsupportedException When the expression is order-dependent.
     */
    private function assertOrderIndependent(Expr $expression): void
    {
        foreach ($this->updates($expression) as $update) {
            $target = $this->target($update);
            $own = $update instanceof Expr\Assign || $update instanceof Expr\AssignOp ? $this->occurrences($update->expr, $target) : 0;
            if ($this->occurrences($expression, $target) !== 1 + $own) {
                throw new UnsupportedException("Unsupported evaluation order: \${$target} is updated and used elsewhere in the same expression.");
            }
        }

        foreach ($this->finder->find($expression, static fn (Node $node): bool => self::conditionalOperands($node) !== []) as $node) {
            foreach (self::conditionalOperands($node) as $operand) {
                if ($this->hasUpdates($operand)) {
                    throw new UnsupportedException('Unsupported update in a conditionally evaluated operand.');
                }
            }
        }
    }

    /**
     * Returns the local variable an update changes.
     *
     * @param Expr $update Update node.
     * @return string Variable name without the dollar sign.
     * @throws UnsupportedException When the target is not an ordinary local variable.
     */
    private function target(Expr $update): string
    {
        $var = $update->var ?? null;
        $name = $var instanceof Expr\Variable ? $var->name : null;

        return is_string($name) && $this->variables->isLocal($name)
            ? $name
            : throw new UnsupportedException('Only assignments to local variables are supported.');
    }

    /**
     * Lists the update nodes of an expression.
     *
     * @param Node $node Expression to search.
     * @return list<Expr> Update nodes in source order.
     */
    private function updates(Node $node): array
    {
        /** @var list<Expr> */
        return $this->finder->find($node, static fn (Node $candidate): bool => self::isUpdate($candidate));
    }

    /**
     * Counts the occurrences of a named variable.
     *
     * @param Node $node Expression to search.
     * @param string $name Variable name without the dollar sign.
     * @return int Number of variable nodes with that name.
     */
    private function occurrences(Node $node, string $name): int
    {
        return count($this->finder->find($node, static fn (Node $candidate): bool => $candidate instanceof Expr\Variable && $candidate->name === $name));
    }

    /**
     * Tells whether a node changes a variable.
     *
     * @param Node $node PHP node.
     * @return bool True for assignments, compound assignments, reference assignments and increments.
     */
    public static function isUpdate(Node $node): bool
    {
        return $node instanceof Expr\Assign
            || $node instanceof Expr\AssignOp
            || $node instanceof Expr\AssignRef
            || $node instanceof Expr\PreInc
            || $node instanceof Expr\PostInc
            || $node instanceof Expr\PreDec
            || $node instanceof Expr\PostDec;
    }

    /**
     * Builds the binary operation a compound assignment applies.
     *
     * @param Expr\AssignOp $update Compound assignment.
     * @param Expr $variable Target variable.
     * @param Expr $operand Lowered right-hand side.
     * @return BinaryOp Operation with the same operator.
     * @throws UnsupportedException For ??=, which evaluates its operand conditionally.
     */
    private static function binary(Expr\AssignOp $update, Expr $variable, Expr $operand): BinaryOp
    {
        $class = BinaryOp::class . substr($update::class, strlen(Expr\AssignOp::class));

        return !$update instanceof Expr\AssignOp\Coalesce && is_a($class, BinaryOp::class, true)
            ? new $class($variable, $operand)
            : throw new UnsupportedException('Unsupported update expression: ' . $update->getType());
    }

    /**
     * Lists the operands PHP evaluates only depending on another operand's value.
     *
     * @param Node $node PHP node.
     * @return list<Expr> Conditionally evaluated operands.
     */
    private static function conditionalOperands(Node $node): array
    {
        return match (true) {
            $node instanceof BinaryOp\BooleanAnd,
            $node instanceof BinaryOp\BooleanOr,
            $node instanceof BinaryOp\LogicalAnd,
            $node instanceof BinaryOp\LogicalOr,
            $node instanceof BinaryOp\Coalesce => [$node->right],
            $node instanceof Expr\Ternary => array_values(array_filter([$node->if, $node->else])),
            default => [],
        };
    }
}
