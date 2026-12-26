<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Data\DecisionData;
use PHPVerify\Analysis\Data\OutcomeData;
use PHPVerify\Analysis\Enum\OutcomeEnum;

/**
 * Compiles `$left ?? $right`: the left value when it exists and is not null, otherwise the right operand.
 *
 * A variable or element on the left may be absent; any other left operand, and the offsets of an element, are
 * evaluated as usual, once.
 */
class CoalesceRule extends AbstractConditionalRule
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

    /** @inheritDoc */
    public function decision(Expr $node): DecisionData
    {
        assert($node instanceof Expr\BinaryOp\Coalesce);

        return new DecisionData(
            self::evaluated($node->left),
            new Expr\Isset_([$node->left]),
            new OutcomeData($node->left, OutcomeEnum::Present),
            new OutcomeData($node->right),
        );
    }

    /**
     * Lists the parts of the left operand PHP evaluates whether or not the value exists.
     *
     * @param Expr $left Left operand or container of an element.
     * @return list<Expr> Offsets, preceded by the operand itself unless it is a variable or an element.
     */
    private static function evaluated(Expr $left): array
    {
        return match (true) {
            $left instanceof Expr\Variable => [],
            $left instanceof Expr\ArrayDimFetch && $left->dim !== null => [...self::evaluated($left->var), $left->dim],
            default => [$left],
        };
    }
}
