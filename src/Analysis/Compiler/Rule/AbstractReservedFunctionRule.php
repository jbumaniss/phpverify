<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;

/**
 * A reserved contract function in the `PHPVerify` namespace, such as `\PHPVerify\position()`.
 *
 * PHP has no such functions, so only contract compilers install these rules; program code calling them gives unknown.
 */
abstract class AbstractReservedFunctionRule implements ExpressionRuleInterface
{
    /**
     * Accepts calls of the reserved function with its number of plain positional arguments.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for a call of this function.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\FuncCall
            && $node->name instanceof Name
            && strtolower($node->name->toString()) === strtolower($this->functionName())
            && count($node->args) === $this->arity()
            && array_filter($node->args, static fn ($arg): bool => !$arg instanceof Arg || $arg->unpack || $arg->byRef || $arg->name !== null) === [];
    }

    /**
     * Returns the function's fully qualified name without the leading backslash.
     *
     * @return string Function name.
     */
    abstract protected function functionName(): string;

    /**
     * Returns the number of arguments the function takes.
     *
     * @return int Argument count.
     */
    abstract protected function arity(): int;
}
