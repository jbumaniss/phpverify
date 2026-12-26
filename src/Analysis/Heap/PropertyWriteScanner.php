<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Finds code that may write, unset or take a reference to an object property, so that a class's writers can be
 * identified before trusting its objects.
 *
 * The scan is syntactic and conservative: any property passed to a call may be passed by reference, closures may
 * be bound to the class, and code run by eval, include or require may write anything the method could.
 */
class PropertyWriteScanner
{
    /**
     * Tells whether a function body may change object properties.
     *
     * @param Stmt\ClassMethod|Stmt\Function_ $function Function or method declaration.
     * @return bool True when some node may write a property.
     */
    public function writes(Stmt\ClassMethod|Stmt\Function_ $function): bool
    {
        return (new NodeFinder())->findFirst($function->stmts ?? [], $this->isWrite(...)) !== null;
    }

    /**
     * Tells whether any of the given nodes may write a property.
     *
     * @param list<Node> $nodes Statements or expressions to inspect, including their descendants.
     * @return bool True when some node may write a property.
     */
    public function writesIn(array $nodes): bool
    {
        return (new NodeFinder())->findFirst($nodes, $this->isWrite(...)) !== null;
    }

    /**
     * Tells whether one node may change a property.
     *
     * Override to recognise further writing constructs.
     *
     * @param Node $node Node of the body.
     * @return bool True for property writes, unsets, references, by-reference iteration and array elements, properties passed to calls, closures, eval, include and require.
     */
    protected function isWrite(Node $node): bool
    {
        return match (true) {
            $node instanceof Expr\Assign, $node instanceof Expr\AssignOp, $node instanceof Expr\AssignRef => $this->targetsProperty($node->var) || ($node instanceof Expr\AssignRef && $this->targetsProperty($node->expr)),
            $node instanceof Expr\PreInc, $node instanceof Expr\PostInc, $node instanceof Expr\PreDec, $node instanceof Expr\PostDec => $this->targetsProperty($node->var),
            $node instanceof Stmt\Unset_ => array_filter($node->vars, $this->targetsProperty(...)) !== [],
            $node instanceof Stmt\Foreach_ => $this->targetsProperty($node->valueVar) || ($node->keyVar !== null && $this->targetsProperty($node->keyVar)) || ($node->byRef && $this->targetsProperty($node->expr)),
            $node instanceof Expr\CallLike => !$node->isFirstClassCallable() && array_filter($node->getArgs(), fn (Node\Arg $argument): bool => $this->targetsProperty($argument->value)) !== [],
            $node instanceof Node\ArrayItem => $node->byRef && $this->targetsProperty($node->value),
            $node instanceof Expr\Closure, $node instanceof Expr\ArrowFunction, $node instanceof Expr\Eval_, $node instanceof Expr\Include_ => true,
            default => false,
        };
    }

    /**
     * Tells whether an expression denotes a property or a part of one, such as an element or a destructuring target.
     *
     * @param Node|null $node Target expression.
     * @return bool True when writing the expression writes a property.
     */
    private function targetsProperty(?Node $node): bool
    {
        return match (true) {
            $node instanceof Expr\PropertyFetch, $node instanceof Expr\NullsafePropertyFetch, $node instanceof Expr\StaticPropertyFetch => true,
            $node instanceof Expr\ArrayDimFetch => $this->targetsProperty($node->var),
            $node instanceof Expr\List_, $node instanceof Expr\Array_ => array_filter($node->items, fn (?Node\ArrayItem $item): bool => $item !== null && $this->targetsProperty($item->value)) !== [],
            default => false,
        };
    }
}
