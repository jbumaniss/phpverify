<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Decides, before a loop body is explored, whether its iterations may change object state or create objects.
 *
 * The decision over-approximates: a loop judged free of effects whose iteration still changes object state is
 * rejected when the iteration returns to the head.
 */
class LoopHeapEffects
{
    /**
     * @param PropertyWriteScanner $writes Scanner recognising property writes.
     */
    public function __construct(private readonly PropertyWriteScanner $writes = new PropertyWriteScanner()) {}

    /**
     * Tells whether the loop may change object state.
     *
     * @param Stmt $loop Loop statement.
     * @return bool True when it writes a property or contains a call or object creation.
     */
    public function changes(Stmt $loop): bool
    {
        return $this->writes->writesIn([$loop]) || $this->allocates($loop);
    }

    /**
     * Tells whether the loop may create objects, directly or through a call.
     *
     * @param Stmt $loop Loop statement.
     * @return bool True when it contains object creation or a call that may reach user code.
     */
    public function allocates(Stmt $loop): bool
    {
        return (new NodeFinder())->findFirst([$loop], $this->mayCallUserCode(...)) !== null;
    }

    /**
     * Tells whether one node creates an object or calls code that may change object state.
     *
     * Override to treat further calls as free of object effects.
     *
     * @param Node $node Node of the loop.
     * @return bool True for object creation, method calls and calls of functions PHP does not define.
     */
    protected function mayCallUserCode(Node $node): bool
    {
        return match (true) {
            $node instanceof Expr\New_, $node instanceof Expr\MethodCall, $node instanceof Expr\NullsafeMethodCall, $node instanceof Expr\StaticCall => true,
            $node instanceof Expr\FuncCall => !$node->name instanceof Node\Name\FullyQualified || !$this->isBuiltin($node->name->toString()),
            default => false,
        };
    }

    /**
     * Tells whether PHP itself defines a function, whatever functions the process running the analysis has loaded.
     *
     * @param string $name Fully qualified function name without leading backslash.
     * @return bool True for functions of PHP and its extensions.
     */
    private function isBuiltin(string $name): bool
    {
        return function_exists($name) && (new \ReflectionFunction($name))->isInternal();
    }
}
