<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Compiles integer negation.
 */
class UnaryMinusRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * Accepts unary minus nodes.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for unary minus.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\UnaryMinus;
    }

    /**
     * Lists the negated operand.
     *
     * @param Expr $node Unary minus node.
     * @return list<Expr> Operands in evaluation order.
     */
    public function evaluationOrder(Expr $node): array
    {
        return [$node->expr];
    }

    /**
     * Negates the integer operand under the compiler's arithmetic semantics.
     *
     * @param Expr $node Unary minus node.
     * @param array<string, ExpressionData> $variables Variable scope for the operand.
     * @param ExpressionCompiler $compiler Compiler for the operand.
     * @return ExpressionData Negated integer.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        $operand = $compiler->compile($node->expr, $variables)->requireSort(SortEnum::Int);

        return $compiler->integers()->arithmetic(SmtBuilder::apply('-', $operand->term), $operand->safe);
    }
}
