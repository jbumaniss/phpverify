<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\Handler\ForeachHandler;

/**
 * Compiles the reserved contract function `\PHPVerify\position()`: the number of entries the innermost foreach has visited.
 *
 * It is available in the invariants of a foreach loop only; contract compilers install it, program compilers do not,
 * since PHP has no such function.
 */
class PositionRule implements ExpressionRuleInterface
{
    /**
     * Accepts calls of the reserved function without arguments.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for `\PHPVerify\position()`.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\FuncCall
            && $node->name instanceof Name
            && strtolower($node->name->toString()) === strtolower($this->functionName())
            && $node->args === [];
    }

    /**
     * Reads the hidden position of the innermost foreach.
     *
     * @param Expr $node Call accepted by supports().
     * @param array<string, ExpressionData> $variables Scope; inside a foreach it holds the hidden position.
     * @param ExpressionCompiler $compiler Unused compiler.
     * @return ExpressionData Integer position.
     * @throws UnsupportedException Outside the invariants of a foreach loop.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        return $variables[ForeachHandler::POSITION_VARIABLE]
            ?? throw new UnsupportedException("\\{$this->functionName()}() is only available in foreach invariants.");
    }

    /**
     * Returns the reserved function's fully qualified name without the leading backslash.
     *
     * @return string Function name.
     */
    protected function functionName(): string
    {
        return 'PHPVerify\position';
    }
}
