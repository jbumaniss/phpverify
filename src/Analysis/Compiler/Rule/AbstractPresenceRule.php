<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\InitializationEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Policy\VariablePolicy;

/**
 * Shared basis of the constructs that test a variable without requiring it to exist: isset(), empty() and ??.
 *
 * A variable is read only where the state establishes it as definitely initialized or definitely uninitialized;
 * a potentially initialized variable gives unknown, since a missing binding is never proof of absence.
 */
abstract class AbstractPresenceRule implements ExpressionRuleInterface
{
    /**
     * @param VariablePolicy $policy Policy deciding which names are locals.
     */
    public function __construct(private readonly VariablePolicy $policy) {}

    /**
     * Returns a tested variable's value, or null when it definitely does not exist.
     *
     * @param Expr $node Tested expression.
     * @param array<string, ExpressionData> $variables Variable scope of the compilation.
     * @param ExpressionCompiler $compiler Compiler providing what the state establishes.
     * @return ExpressionData|null Value of an initialized variable; null for an uninitialized one.
     * @throws UnsupportedException For other expressions, non-local variables and potentially initialized variables.
     */
    protected function presence(Expr $node, array $variables, ExpressionCompiler $compiler): ?ExpressionData
    {
        $name = $this->localName($node);

        return match ($compiler->initialization($name, $variables)) {
            InitializationEnum::Initialized => $variables[$name],
            InitializationEnum::Uninitialized => null,
            InitializationEnum::Potential => throw new UnsupportedException("Cannot establish whether \${$name} is initialized."),
        };
    }

    /**
     * Returns the name of a statically named local variable.
     *
     * @param Expr $node Tested expression.
     * @return string Variable name without the dollar sign.
     * @throws UnsupportedException For any other expression.
     */
    private function localName(Expr $node): string
    {
        $name = $node instanceof Expr\Variable ? $node->name : null;

        return is_string($name) && $this->policy->isLocal($name)
            ? $name
            : throw new UnsupportedException("Unsupported operand of a presence test: {$node->getType()}.");
    }
}
