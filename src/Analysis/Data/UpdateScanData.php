<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * Facts about the updates of one expression, collected in a single bounded traversal.
 */
final readonly class UpdateScanData
{
    /**
     * @param array<int, int> $updatesBelow Number of updates in the subtree of each node containing any, by node object id.
     * @param array<string, int> $occurrences Number of occurrences of each statically named variable.
     * @param list<array{Expr, string|null, int}> $updates Each update in post-order, its statically named target and that target's occurrences inside the update's own assigned expression.
     */
    public function __construct(
        public array $updatesBelow,
        public array $occurrences,
        public array $updates,
    ) {}

    /**
     * Returns the number of updates in a node's subtree, the node included.
     *
     * @param Node $node Node of the scanned expression.
     * @return int Update count; zero for nodes outside the expression.
     */
    public function updatesIn(Node $node): int
    {
        return $this->updatesBelow[spl_object_id($node)] ?? 0;
    }
}
