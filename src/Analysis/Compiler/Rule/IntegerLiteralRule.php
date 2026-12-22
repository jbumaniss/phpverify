<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\Int_;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Compiles integer literals.
 */
class IntegerLiteralRule implements ExpressionRuleInterface
{
    /**
     * Accepts integer literal nodes.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for integer literals.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Int_;
    }

    /**
     * Compiles the literal to an SMT numeral.
     *
     * @param Expr $node Integer literal node.
     * @param array<string, ExpressionData> $variables Unused variable scope.
     * @param ExpressionCompiler $compiler Unused compiler.
     * @return ExpressionData Integer constant.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        return new ExpressionData(SortEnum::Int, SmtBuilder::integer($node->value));
    }
}
