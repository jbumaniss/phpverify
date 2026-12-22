<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Compiles && and || so the right operand only needs to be safe when it is evaluated.
 */
class ShortCircuitRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * Accepts Boolean and/or nodes.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for && and ||.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof BinaryOp\BooleanAnd || $node instanceof BinaryOp\BooleanOr;
    }

    /**
     * Lists only the left operand; the right one is evaluated conditionally.
     *
     * @param Expr $node Boolean and/or node.
     * @return list<Expr> The left operand.
     */
    public function evaluationOrder(Expr $node): array
    {
        return [$node->left];
    }

    /**
     * Combines the operands and guards the right operand's safety by the left value.
     *
     * @param Expr $node Boolean and/or node.
     * @param array<string, ExpressionData> $variables Variable scope for the operands.
     * @param ExpressionCompiler $compiler Compiler for the operands.
     * @return ExpressionData Boolean result.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        $left = $compiler->compile($node->left, $variables)->requireSort(SortEnum::Bool);
        $right = $compiler->compile($node->right, $variables)->requireSort(SortEnum::Bool);
        $conjunction = $node instanceof BinaryOp\BooleanAnd;
        $evaluatesRight = $conjunction ? $left->term : SmtBuilder::not($left->term);

        return new ExpressionData(
            SortEnum::Bool,
            SmtBuilder::apply($conjunction ? 'and' : 'or', $left->term, $right->term),
            SmtBuilder::and($left->safe, SmtBuilder::implies($evaluatesRight, $right->safe)),
        );
    }
}
