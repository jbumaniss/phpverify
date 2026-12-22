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
 * Shared compilation of binary operators over two integer operands.
 */
abstract class AbstractIntegerBinaryRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * Maps supported PHP operator node classes to SMT function symbols.
     *
     * @return array<class-string<BinaryOp>, string> Node class mapped to SMT operator.
     */
    abstract protected function operators(): array;

    /**
     * Builds the result expression from the applied term.
     *
     * @param string $term SMT application of the operator.
     * @param string $safe Combined safety condition of the operands.
     * @param ExpressionCompiler $compiler Compiler providing shared semantics.
     * @return ExpressionData Result expression.
     */
    abstract protected function result(string $term, string $safe, ExpressionCompiler $compiler): ExpressionData;

    /**
     * Accepts binary operators listed in operators().
     *
     * @param Expr $node PHP expression node.
     * @return bool True for mapped operators.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof BinaryOp && isset($this->operators()[$node::class]);
    }

    /**
     * Lists both operands, left first.
     *
     * @param Expr $node Binary operator node.
     * @return list<Expr> Operands in evaluation order.
     */
    public function evaluationOrder(Expr $node): array
    {
        return [$node->left, $node->right];
    }

    /**
     * Compiles both integer operands and applies the mapped operator.
     *
     * @param Expr $node Binary operator node.
     * @param array<string, ExpressionData> $variables Variable scope for the operands.
     * @param ExpressionCompiler $compiler Compiler for the operands.
     * @return ExpressionData Result expression.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        $left = $compiler->compile($node->left, $variables)->requireSort(SortEnum::Int);
        $right = $compiler->compile($node->right, $variables)->requireSort(SortEnum::Int);
        $term = SmtBuilder::apply($this->operators()[$node::class], $left->term, $right->term);

        return $this->result($term, SmtBuilder::and($left->safe, $right->safe), $compiler);
    }
}
