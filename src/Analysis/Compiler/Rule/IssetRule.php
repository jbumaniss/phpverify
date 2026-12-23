<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\PresenceData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Compiles isset() of local variables and their elements: true when every one exists and is not null.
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
     * Conjoins the presence of every variable or element; their offsets are always evaluated.
     *
     * @param Expr $node isset() node.
     * @param array<string, ExpressionData> $variables Variable scope of the compilation.
     * @param ExpressionCompiler $compiler Compiler providing what the state establishes.
     * @return ExpressionData Boolean result.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        $tested = array_map(fn (Expr $var): PresenceData => $this->presence($var, $variables, $compiler), $node->vars);

        return new ExpressionData(
            SortEnum::Bool,
            SmtBuilder::and(...array_map(static fn (PresenceData $presence): string => $presence->isSet(), $tested)),
            SmtBuilder::and(...array_map(static fn (PresenceData $presence): string => $presence->safe(), $tested)),
        );
    }
}
