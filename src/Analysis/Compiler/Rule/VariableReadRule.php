<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UndefinedVariableException;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Policy\VariablePolicy;

/**
 * Compiles reads of named variables from the current scope.
 */
class VariableReadRule implements ExpressionRuleInterface
{
    /**
     * @param VariablePolicy $policy Policy deciding which names are locals.
     */
    public function __construct(private readonly VariablePolicy $policy) {}

    /**
     * Accepts variables with a literal name.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for statically named variables.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\Variable && is_string($node->name);
    }

    /**
     * Returns the variable's current symbolic value.
     *
     * @param Expr $node Variable node.
     * @param array<string, ExpressionData> $variables Symbolic value of each initialized variable.
     * @param ExpressionCompiler $compiler Unused compiler.
     * @return ExpressionData Current value.
     * @throws UndefinedVariableException When a local has no value; UnsupportedException for non-locals.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        return $variables[$node->name] ?? throw $this->missing($node->name);
    }

    /**
     * Builds the exception for a variable without a value.
     *
     * @param string $name Variable name without the dollar sign.
     * @return UnsupportedException UndefinedVariableException for locals, UnsupportedException otherwise.
     */
    private function missing(string $name): UnsupportedException
    {
        return $this->policy->isLocal($name)
            ? new UndefinedVariableException("Undefined variable: \$$name.")
            : new UnsupportedException("Unsupported variable: \$$name.");
    }
}
