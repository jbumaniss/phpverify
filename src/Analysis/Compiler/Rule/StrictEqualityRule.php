<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\IdentityComparableInterface;

/**
 * Compiles === and !== between operands of one type, of types one of which accepts the other's values, or of types one of which compares itself with the other.
 */
class StrictEqualityRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * Accepts identity and non-identity nodes.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for === and !==.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof BinaryOp\Identical || $node instanceof BinaryOp\NotIdentical;
    }

    /**
     * Lists both operands, left first.
     *
     * @param Expr $node Identity node.
     * @return list<Expr> Operands in evaluation order.
     */
    public function evaluationOrder(Expr $node): array
    {
        return [$node->left, $node->right];
    }

    /**
     * Compares the operands for equality, negating for !==.
     *
     * Operands of different types are compared in the type that accepts both, as `?int` accepts `int` and `null`.
     *
     * @param Expr $node Identity node.
     * @param array<string, ExpressionData> $variables Variable scope for the operands.
     * @param ExpressionCompiler $compiler Compiler for the operands.
     * @return ExpressionData Boolean result.
     * @throws UnsupportedException When neither operand's type accepts the other's values.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        $left = $compiler->compile($node->left, $variables);
        $right = $compiler->compile($node->right, $variables);
        $equal = self::crossTypeIdentity($left, $right) ?? self::commonTypeIdentity($left, $right);

        return new ExpressionData(
            SortEnum::Bool,
            $node instanceof BinaryOp\NotIdentical ? SmtBuilder::not($equal) : $equal,
            SmtBuilder::and($left->safe, $right->safe),
        );
    }

    /**
     * Compares values of types that do not convert to each other but that one of them compares with the other.
     *
     * @param ExpressionData $left Left operand.
     * @param ExpressionData $right Right operand.
     * @return string|null Boolean SMT term, or null when neither type compares this way.
     */
    private static function crossTypeIdentity(ExpressionData $left, ExpressionData $right): ?string
    {
        if ($right->convertsTo($left->sort) || $left->convertsTo($right->sort)) {
            return null;
        }

        $fromLeft = $left->sort instanceof IdentityComparableInterface ? $left->sort->identicalTo($left->term, $right) : null;

        return $fromLeft ?? ($right->sort instanceof IdentityComparableInterface ? $right->sort->identicalTo($right->term, $left) : null);
    }

    /**
     * Converts both operands to the type that accepts the other's values and compares them in that type.
     *
     * @param ExpressionData $left Left operand.
     * @param ExpressionData $right Right operand.
     * @return string Boolean SMT term.
     * @throws UnsupportedException When neither operand's type accepts the other's values.
     */
    private static function commonTypeIdentity(ExpressionData $left, ExpressionData $right): string
    {
        $common = $right->convertsTo($left->sort) || !$left->convertsTo($right->sort) ? $left->sort : $right->sort;

        return $common->identical($left->convertTo($common)->term, $right->convertTo($common)->term);
    }
}
