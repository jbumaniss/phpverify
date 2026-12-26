<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Data\DecisionData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Implemented by an expression rule whose node evaluates some operands only on some paths.
 *
 * The decision describes PHP's evaluation once, for both uses: ConditionalFolder compiles it into one term when it
 * has no effects, and the side-effect evaluator otherwise follows each branch on its own path. Effects in an operand
 * the decision does not mention are unsupported.
 */
interface ConditionalEvaluationInterface
{
    /**
     * Describes how PHP evaluates a node the rule supports.
     *
     * @param Expr $node PHP expression node.
     * @return DecisionData First step of the evaluation.
     * @throws UnsupportedException When the node cannot be described.
     */
    public function decision(Expr $node): DecisionData;
}
