<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Compiles the true and false constants.
 */
class BooleanConstantRule implements ExpressionRuleInterface
{
    /**
     * Maps lowercase PHP constant names to SMT literals.
     *
     * @return array<string, string> Constant name mapped to SMT term.
     */
    protected function constants(): array
    {
        return ['true' => SmtBuilder::true(), 'false' => SmtBuilder::false()];
    }

    /**
     * Accepts fetches of the mapped Boolean constants.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for true or false.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\ConstFetch && isset($this->constants()[$node->name->toLowerString()]);
    }

    /**
     * Compiles the constant to its SMT literal.
     *
     * @param Expr $node Constant fetch node.
     * @param array<string, ExpressionData> $variables Unused variable scope.
     * @param ExpressionCompiler $compiler Unused compiler.
     * @return ExpressionData Boolean constant.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        return new ExpressionData(SortEnum::Bool, $this->constants()[$node->name->toLowerString()]);
    }
}
