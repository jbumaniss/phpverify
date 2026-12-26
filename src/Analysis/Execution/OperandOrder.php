<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\DecisionData;
use PHPVerify\Analysis\Data\UpdateScanData;
use PHPVerify\Analysis\Enum\OutcomeEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Rejects expressions whose value would depend on when PHP fetches an updated variable.
 *
 * Within one operation PHP may read a plain variable operand only after evaluating the others, so an updated variable
 * may appear only as the update's target or inside its own assigned expression. A conditional expression evaluates
 * its operands completely before one of its outcomes, so an update in either does not conflict with the other.
 */
final class OperandOrder
{
    /**
     * Checks every update of an expression.
     *
     * Updates of targets other than variables are rejected when applied.
     *
     * @param Expr $expression Whole expression.
     * @param UpdateScanData $scan Its scan.
     * @throws UnsupportedException When the expression is order-dependent.
     */
    public static function assertIndependent(Expr $expression, UpdateScanData $scan): void
    {
        foreach ($scan->updates as [$update, $target, $own]) {
            $containing = [];
            if ($target !== null && $scan->occurrences[$target] !== 1 + $own && self::conflicts($expression, $update, $target, $scan, $containing)) {
                throw new UnsupportedException("Unsupported evaluation order: \${$target} is updated and used elsewhere in the same expression.");
            }
        }
    }

    /**
     * Tells whether a node mentions one of the given variables.
     *
     * @param Node $node Node to inspect with its descendants.
     * @param list<string> $names Variable names.
     * @return bool True when one occurs.
     */
    public static function mentions(Node $node, array $names): bool
    {
        return ($node instanceof Expr\Variable && in_array($node->name, $names, true))
            || self::any(ExpressionCompiler::children($node), static fn (Node $child): bool => self::mentions($child, $names));
    }

    /**
     * Tells whether PHP may read the updated variable elsewhere in a node before or after the update.
     *
     * @param Node $node Node to inspect.
     * @param Node $update Update expression.
     * @param string $target Variable it updates.
     * @param UpdateScanData $scan Scan of the whole expression.
     * @param array<int, bool> $containing Whether each node inspected so far contains the update, by object id.
     * @return bool True when an occurrence outside the update is not separated from it.
     */
    private static function conflicts(Node $node, Node $update, string $target, UpdateScanData $scan, array &$containing): bool
    {
        $decision = $scan->decision($node);

        return match (true) {
            $node === $update => false,
            !self::contains($node, $update, $containing) => self::mentions($node, [$target]),
            default => self::any(
                $decision === null ? ExpressionCompiler::children($node) : self::unsequenced($decision, $update, $containing),
                static function (Node $child) use ($update, $target, $scan, &$containing): bool {
                    return self::conflicts($child, $update, $target, $scan, $containing);
                },
            ),
        };
    }

    /**
     * Lists the parts of a conditional expression that no completed evaluation separates from an update in it.
     *
     * @param DecisionData $decision Decision of the expression.
     * @param Node $update Update it contains.
     * @param array<int, bool> $containing Whether each node inspected so far contains the update, by object id.
     * @return list<Expr> All operands and what the decision tests when an operand contains the update, otherwise the outcome containing it.
     */
    private static function unsequenced(DecisionData $decision, Node $update, array &$containing): array
    {
        $contains = static function (Expr $part) use ($update, &$containing): bool {
            return self::contains($part, $update, $containing);
        };
        $operands = $decision->operands();

        return self::any($operands, $contains)
            ? [...$operands, ...$decision->outcomes(OutcomeEnum::Present)]
            : array_values(array_filter($decision->outcomes(), $contains));
    }

    /**
     * Tells whether a node is another node or one of its descendants, searching each subtree once.
     *
     * @param Node $node Node to search.
     * @param Node $searched Node to find by identity.
     * @param array<int, bool> $containing Answers found so far, by object id.
     * @return bool True when found.
     */
    private static function contains(Node $node, Node $searched, array &$containing): bool
    {
        return $containing[spl_object_id($node)] ??= $node === $searched
            || self::any(ExpressionCompiler::children($node), static function (Node $child) use ($searched, &$containing): bool {
                return self::contains($child, $searched, $containing);
            });
    }

    /**
     * Tells whether a condition holds for some node.
     *
     * @param list<Node> $nodes Nodes.
     * @param \Closure(Node): bool $condition Condition.
     * @return bool True when one satisfies it.
     */
    private static function any(array $nodes, \Closure $condition): bool
    {
        foreach ($nodes as $node) {
            if ($condition($node)) {
                return true;
            }
        }

        return false;
    }
}
