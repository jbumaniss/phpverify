<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Compiles isset() of local variables: true when every variable exists and is not null.
 */
class IssetRule extends AbstractPresenceRule
{
    /**
     * Accepts isset() constructs.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for isset().
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\Isset_;
    }

    /**
     * Conjoins the presence of every variable.
     *
     * @param Expr $node isset() node.
     * @param array<string, ExpressionData> $variables Variable scope of the compilation.
     * @param ExpressionCompiler $compiler Compiler providing what the state establishes.
     * @return ExpressionData Boolean result.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        $present = array_map(fn (Expr $var): string => $this->isSet($this->presence($var, $variables, $compiler)), $node->vars);

        return new ExpressionData(SortEnum::Bool, SmtBuilder::and(...$present));
    }

    /**
     * Builds the condition that a tested variable is set.
     *
     * @param ExpressionData|null $value Value of the variable; null when it does not exist.
     * @return string Boolean SMT term.
     */
    private function isSet(?ExpressionData $value): string
    {
        return $value === null ? SmtBuilder::false() : SmtBuilder::not($value->sort->nullness($value->term));
    }
}
