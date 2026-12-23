<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ByteStringType;

/**
 * Compiles single- and double-quoted string literals without interpolation to their bytes.
 */
class StringLiteralRule implements ExpressionRuleInterface
{
    /**
     * Accepts string literals; interpolated strings are separate nodes.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for string literals.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Scalar\String_;
    }

    /**
     * Compiles the literal's bytes, as the parser decoded its escape sequences.
     *
     * @param Expr $node String literal node.
     * @param array<string, ExpressionData> $variables Unused variable scope.
     * @param ExpressionCompiler $compiler Unused compiler.
     * @return ExpressionData String constant.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        return new ExpressionData(new ByteStringType(), SmtBuilder::string($node->value));
    }
}
