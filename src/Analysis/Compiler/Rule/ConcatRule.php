<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ByteStringType;

/**
 * Compiles `.`: both operands converted to strings by their types, then joined.
 */
class ConcatRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * Accepts concatenations.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for `.`.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof BinaryOp\Concat;
    }

    /**
     * Lists both operands, which PHP always evaluates left to right.
     *
     * @param Expr $node Concatenation node.
     * @return list<Expr> Left and right operands.
     */
    public function evaluationOrder(Expr $node): array
    {
        return [$node->left, $node->right];
    }

    /**
     * Joins the string conversions of both operands.
     *
     * @param Expr $node Concatenation node.
     * @param array<string, ExpressionData> $variables Variable scope for the operands.
     * @param ExpressionCompiler $compiler Compiler for the operands.
     * @return ExpressionData String result.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        [$left, $right] = $compiler->compileOperands([$node->left, $node->right], $variables);

        return new ExpressionData(
            new ByteStringType(),
            SmtBuilder::apply('str.++', $left->sort->stringValue($left->term), $right->sort->stringValue($right->term)),
            SmtBuilder::and($left->safe, $right->safe),
        );
    }
}
