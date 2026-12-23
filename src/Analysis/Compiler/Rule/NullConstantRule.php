<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Type\NullType;

/**
 * Compiles the null constant.
 */
class NullConstantRule implements ExpressionRuleInterface
{
    /**
     * Accepts fetches of the null constant.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for null.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\ConstFetch && $node->name->toLowerString() === 'null';
    }

    /**
     * Compiles the constant to the null value.
     *
     * @param Expr $node Constant fetch node.
     * @param array<string, ExpressionData> $variables Unused variable scope.
     * @param ExpressionCompiler $compiler Unused compiler.
     * @return ExpressionData Null value.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        return NullType::value();
    }
}
