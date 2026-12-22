<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Compiles one kind of PHP expression to a symbolic expression.
 */
interface ExpressionRuleInterface
{
    /**
     * Tells whether this rule compiles the given node.
     *
     * @param Expr $node PHP expression node.
     * @return bool True when the rule handles the node.
     */
    public function supports(Expr $node): bool;

    /**
     * Compiles a supported node, delegating sub-expressions to the compiler.
     *
     * @param Expr $node Node accepted by supports().
     * @param array<string, ExpressionData> $variables Symbolic value of each initialized variable.
     * @param ExpressionCompiler $compiler Compiler for operands and shared semantics.
     * @return ExpressionData Compiled expression.
     * @throws UnsupportedException When the node is outside the supported subset.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData;
}
