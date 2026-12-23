<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\PresenceData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\TypeInterface;

/**
 * Compiles `$left ?? $right`: the left value when it exists and is not null, otherwise the right operand.
 *
 * A variable or element on the left may be absent; any other left operand is evaluated as usual. The result has the type
 * that accepts both the non-null left value and the right operand (the right operand's, the non-null left type or
 * the left operand's, in that order), and the right operand needs to be safe
 * only where it is evaluated.
 */
class CoalesceRule extends AbstractPresenceRule implements EvaluationOrderInterface
{
    /**
     * Accepts null-coalescing operations.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for ??.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\BinaryOp\Coalesce;
    }

    /**
     * Lists only the left operand; the right one is evaluated conditionally.
     *
     * @param Expr $node Null-coalescing node.
     * @return list<Expr> The left operand.
     */
    public function evaluationOrder(Expr $node): array
    {
        return [$node->left];
    }

    /**
     * Selects the left value where it is set and the right operand elsewhere.
     *
     * @param Expr $node Null-coalescing node.
     * @param array<string, ExpressionData> $variables Variable scope for the operands.
     * @param ExpressionCompiler $compiler Compiler for the operands.
     * @return ExpressionData Value of the common type.
     * @throws UnsupportedException When the left variable may or may not exist, or no type accepts both operands.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        $left = $node->left instanceof Expr\Variable || $node->left instanceof Expr\ArrayDimFetch
            ? $this->presence($node->left, $variables, $compiler)
            : PresenceData::present($compiler->compile($node->left, $variables));
        $right = $compiler->compile($node->right, $variables);
        $value = $left->value;
        $present = $value?->sort->withoutNull($value);

        return $value === null || $present === null ? $right->withSafety($left->safe()) : $this->select($left, $value, $present, $right);
    }

    /**
     * Combines a left value that may be absent or null with the right operand.
     *
     * @param PresenceData $tested Left operand presence.
     * @param ExpressionData $left Left value.
     * @param ExpressionData $present Left value as its non-null type.
     * @param ExpressionData $right Right operand.
     * @return ExpressionData Value of the common type.
     * @throws UnsupportedException When no type accepts both operands.
     */
    private function select(PresenceData $tested, ExpressionData $left, ExpressionData $present, ExpressionData $right): ExpressionData
    {
        $null = SmtBuilder::not($tested->isSet());
        $type = self::common([$right->sort, $present->sort, $left->sort], $present, $right);
        $chosen = $type->accept($present->withoutSafety());
        $fallback = $type->accept($right->withoutSafety());

        return new ExpressionData(
            $type,
            SmtBuilder::apply('ite', $null, $fallback->term, $chosen->term),
            SmtBuilder::and($left->safe, SmtBuilder::implies($null, $right->safe)),
        );
    }

    /**
     * Returns the first candidate type that accepts both values.
     *
     * @param list<TypeInterface> $candidates Types in order of preference.
     * @param ExpressionData $present Non-null left value.
     * @param ExpressionData $right Right operand.
     * @return TypeInterface Common type.
     * @throws UnsupportedException When no candidate accepts both values.
     */
    private static function common(array $candidates, ExpressionData $present, ExpressionData $right): TypeInterface
    {
        foreach ($candidates as $candidate) {
            if ($present->convertsTo($candidate) && $right->convertsTo($candidate)) {
                return $candidate;
            }
        }

        throw new UnsupportedException("Unsupported null coalescing of {$present->sort->name()} and {$right->sort->name()}.");
    }
}
