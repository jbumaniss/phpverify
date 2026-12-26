<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\ConditionalEvaluationInterface;
use PHPVerify\Analysis\Compiler\ConditionalFolder;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Base of rules fully described by their decision; a rule only states which nodes it supports and how PHP decides them.
 */
abstract class AbstractConditionalRule implements ExpressionRuleInterface, ConditionalEvaluationInterface
{
    /**
     * Folds the decision into one value.
     *
     * @param Expr $node Supported node without effects.
     * @param array<string, ExpressionData> $variables Variable scope for the operands.
     * @param ExpressionCompiler $compiler Compiler for the operands.
     * @return ExpressionData Value of the selected outcome.
     * @throws UnsupportedException When an operand is unsupported or the outcomes have no common type.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        return ConditionalFolder::fold($this->decision($node), $variables, $compiler)
            ?? throw new UnsupportedException("Unsupported conditional expression: {$node->getType()} never gives a value.");
    }
}
