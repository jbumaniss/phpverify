<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Declarations of separately parsed files, shared so that one file can use the contracts of another.
 *
 * Every file keeps its own nodes, whose names were resolved with the namespace and imports of that file alone.
 * Which files a program loads, and in which order, is not known. A name declared in more than one file is therefore
 * ambiguous, whatever kind of declaration uses it and even if one is conditional. An unqualified call in a namespace
 * may fall back to a global function unless its own file declares the namespaced one.
 */
final class DeclarationIndex
{
    /** @var list<Node> */
    private readonly array $nodes;

    /**
     * @param list<list<Node>> $files Name-resolved top-level nodes of each file.
     */
    public function __construct(array $files)
    {
        $declared = array_map($this->declaredNames(...), $files);
        $counts = array_count_values(array_merge(...array_map(array_keys(...), $declared)));
        $shared = array_filter($counts, static fn (int $count): bool => $count > 1);
        foreach ($files as $index => $nodes) {
            $this->withdrawUncertainCalls($nodes, $declared[$index], $counts);
        }

        $nodes = array_merge(...$files);
        $this->nodes = $shared === [] ? $nodes : [...$nodes, ...$this->ambiguous($nodes, $shared)];
    }

    /**
     * Returns the top-level nodes of all files, listing a declaration with an ambiguous name twice so that
     * registries, which never resolve a repeated name, do not resolve it.
     *
     * @return list<Node> Nodes in file order.
     */
    public function nodes(): array
    {
        return $this->nodes;
    }

    /**
     * Lists the names one file declares, functions apart from classes, interfaces, traits and enums.
     *
     * @param list<Node> $nodes Nodes of the file.
     * @return array<string, true> Keys of the declared names, conditional and nested declarations included.
     */
    private function declaredNames(array $nodes): array
    {
        $names = [];
        foreach ((new NodeFinder())->find($nodes, static fn (Node $node): bool => self::key($node) !== null) as $node) {
            $names[(string) self::key($node)] = true;
        }

        return $names;
    }

    /**
     * Withdraws the namespaced name of each unqualified call that only another file declares.
     *
     * @param list<Node> $nodes Nodes of the calling file.
     * @param array<string, true> $own Names the file declares.
     * @param array<string, int> $counts Number of files declaring each name.
     */
    private function withdrawUncertainCalls(array $nodes, array $own, array $counts): void
    {
        foreach ((new NodeFinder())->findInstanceOf($nodes, FuncCall::class) as $call) {
            $name = $call->name instanceof Name ? $call->name->getAttribute('namespacedName') : null;
            $key = $name instanceof Name ? self::functionKey($name) : null;
            if ($key !== null && isset($counts[$key]) && !isset($own[$key])) {
                $call->name->setAttribute('namespacedName', null);
            }
        }
    }

    /**
     * Lists the top-level declarations whose names several files declare.
     *
     * @param list<Node> $nodes Top-level nodes or namespace members.
     * @param array<string, int> $shared Ambiguous names.
     * @return list<Node> Declarations.
     */
    private function ambiguous(array $nodes, array $shared): array
    {
        $found = [];
        foreach ($nodes as $node) {
            $found[] = $node instanceof Stmt\Namespace_
                ? $this->ambiguous(array_values($node->stmts), $shared)
                : (isset($shared[self::key($node) ?? '']) ? [$node] : []);
        }

        return array_merge(...$found);
    }

    /**
     * Returns the key of a declaration's name.
     *
     * @param Node $node Any node.
     * @return string|null Key, or null for other nodes and anonymous classes.
     */
    private static function key(Node $node): ?string
    {
        return match (true) {
            $node instanceof Stmt\Function_ && $node->namespacedName !== null => self::functionKey($node->namespacedName),
            $node instanceof Stmt\ClassLike && $node->namespacedName !== null => 'class ' . $node->namespacedName->toLowerString(),
            default => null,
        };
    }

    /**
     * Returns the key of a function name.
     *
     * @param Name $name Fully qualified function name.
     * @return string Key.
     */
    private static function functionKey(Name $name): string
    {
        return 'function ' . $name->toLowerString();
    }
}
