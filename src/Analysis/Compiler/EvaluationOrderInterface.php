<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler;

use PhpParser\Node\Expr;

/**
 * Optional contract of an expression rule: the operands PHP always evaluates, in evaluation order.
 *
 * Assignments and increments inside a node are supported only within the operands its rule lists here.
 * An update anywhere else in the node, or in a node whose rule does not implement this interface,
 * gives unknown, so a rule for a conditional construct cannot apply updates of an unselected branch.
 */
interface EvaluationOrderInterface
{
    /**
     * Lists the operands evaluated unconditionally, in the order PHP evaluates them.
     *
     * @param Expr $node Node accepted by the rule's supports().
     * @return list<Expr> Direct or nested operand expressions; omit every conditionally evaluated operand.
     */
    public function evaluationOrder(Expr $node): array;
}
