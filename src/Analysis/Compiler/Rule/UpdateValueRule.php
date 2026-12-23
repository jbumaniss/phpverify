<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Compiles an assignment, compound assignment or increment to the result its evaluation already bound.
 *
 * Updates are applied by the side-effect evaluator, which binds each result under resultName(); an
 * update compiled without that binding, such as one in a contract, is unsupported.
 */
class UpdateValueRule implements ExpressionRuleInterface
{
    /** PHP variable names cannot contain this character, so results never shadow program variables. */
    private const string RESULT_PREFIX = '#';

    /**
     * Tells whether a node changes a variable.
     *
     * @param Node $node PHP node.
     * @return bool True for assignments, compound assignments, reference assignments and increments.
     */
    public static function isUpdate(Node $node): bool
    {
        return $node instanceof Expr\Assign
            || $node instanceof Expr\AssignOp
            || $node instanceof Expr\AssignRef
            || $node instanceof Expr\PreInc
            || $node instanceof Expr\PostInc
            || $node instanceof Expr\PreDec
            || $node instanceof Expr\PostDec;
    }

    /**
     * Returns the statically named variable an update changes.
     *
     * @param Expr $update Update node.
     * @return string|null Name of the variable, or of the variable whose element is the target, or null for other targets.
     */
    public static function targetName(Expr $update): ?string
    {
        $var = $update->var ?? null;
        while ($var instanceof Expr\ArrayDimFetch) {
            $var = $var->var;
        }

        return $var instanceof Expr\Variable && is_string($var->name) ? $var->name : null;
    }

    /**
     * Returns the scope name under which the result of one update node is bound.
     *
     * @param Expr $update Update node.
     * @return string Name that is not a valid PHP variable name.
     */
    public static function resultName(Expr $update): string
    {
        return self::RESULT_PREFIX . spl_object_id($update);
    }

    /**
     * Accepts update nodes.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for updates.
     */
    public function supports(Expr $node): bool
    {
        return self::isUpdate($node);
    }

    /**
     * Returns the bound result of the update.
     *
     * @param Expr $node Update node.
     * @param array<string, ExpressionData> $variables Scope holding bound update results.
     * @param ExpressionCompiler $compiler Unused compiler.
     * @return ExpressionData Result of the update.
     * @throws UnsupportedException When the update was not evaluated with side effects.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        return $variables[self::resultName($node)]
            ?? throw new UnsupportedException('Unsupported update in an expression evaluated without side effects: ' . $node->getType());
    }
}
