<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * Facts about the effects of one expression, collected in a single bounded traversal.
 *
 * Effects are updates (assignments, compound assignments, increments), calls applied through a call resolver and throws.
 */
final readonly class UpdateScanData
{
    /**
     * @param array<int, int> $updatesBelow Number of effects in the subtree of each node containing any, by node object id.
     * @param array<string, int> $occurrences Number of occurrences of each statically named variable.
     * @param list<array{Expr, string|null, int}> $updates Each effect in post-order, the statically named variable it updates (null for calls, throws and other targets) and that variable's occurrences inside the update's own assigned expression.
     * @param array<int, DecisionData> $decisions Decision of each conditional expression, by node object id.
     * @param array<int, true> $branching Object ids of nodes to follow path by path although they have no effects.
     */
    public function __construct(
        public array $updatesBelow,
        public array $occurrences,
        public array $updates,
        private array $decisions = [],
        private array $branching = [],
    ) {}

    /**
     * Returns how a conditional expression is evaluated.
     *
     * @param Node $node Node of the scanned expression.
     * @return DecisionData|null Decision; null for other nodes.
     */
    public function decision(Node $node): ?DecisionData
    {
        return $this->decisions[spl_object_id($node)] ?? null;
    }

    /**
     * Returns the number of effects in a node's subtree, the node included.
     *
     * @param Node $node Node of the scanned expression.
     * @return int Effect count; zero for nodes outside the expression.
     */
    public function updatesIn(Node $node): int
    {
        return $this->updatesBelow[spl_object_id($node)] ?? 0;
    }

    /**
     * Returns the same facts marking nodes that must be followed path by path although they have no effects.
     *
     * @param array<int, true> $branching Object ids of the conditional expressions and of the nodes containing them.
     * @return self Marked facts.
     */
    public function withBranching(array $branching): self
    {
        return new self($this->updatesBelow, $this->occurrences, $this->updates, $this->decisions, $branching);
    }

    /**
     * Tells whether evaluating a node changes the state or splits its path.
     *
     * @param Node $node Node of the scanned expression.
     * @return bool True for nodes with effects or marked by withBranching().
     */
    public function needsWalk(Node $node): bool
    {
        return $this->updatesIn($node) > 0 || isset($this->branching[spl_object_id($node)]);
    }
}
