<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Compiles enum cases such as `Suit::Hearts`; other class constants, `Suit::class` included, are not supported.
 */
class EnumCaseRule implements ExpressionRuleInterface
{
    /**
     * Accepts constants of a named class.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for `Name::Constant`.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\ClassConstFetch && $node->class instanceof Name && $node->name instanceof Identifier;
    }

    /**
     * Returns the named case.
     *
     * @param Expr $node Class constant node.
     * @param array<string, ExpressionData> $variables Unused variable scope.
     * @param ExpressionCompiler $compiler Compiler knowing the enums of the source.
     * @return ExpressionData Case value.
     * @throws UnsupportedException When the name does not certainly denote a case of an enum of the source.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        assert($node instanceof Expr\ClassConstFetch && $node->class instanceof Name && $node->name instanceof Identifier);
        $case = $compiler->enums()->named($node->class, $compiler->heaps()->scopeClass())?->case($node->name->toString());

        return $case ?? throw new UnsupportedException(
            "Unsupported expression: Expr_ClassConstFetch. {$node->class->toString()}::{$node->name->toString()} is not a case of an enum declared in the analysed source"
            . ($node->class instanceof Name\FullyQualified ? '.' : '; contracts must write the fully qualified enum name, such as \App\Suit::Hearts.'),
        );
    }
}
