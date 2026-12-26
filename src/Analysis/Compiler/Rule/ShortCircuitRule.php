<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Name;
use PHPVerify\Analysis\Data\DecisionData;
use PHPVerify\Analysis\Data\OutcomeData;
use PHPVerify\Analysis\Enum\OutcomeEnum;

/**
 * Compiles && and ||: the right operand is evaluated only when the left one does not decide the Boolean result.
 */
class ShortCircuitRule extends AbstractConditionalRule
{
    /**
     * Accepts Boolean and/or nodes.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for && and ||.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof BinaryOp\BooleanAnd || $node instanceof BinaryOp\BooleanOr;
    }

    /** @inheritDoc */
    public function decision(Expr $node): DecisionData
    {
        assert($node instanceof BinaryOp);
        $right = new OutcomeData($node->right, OutcomeEnum::Truth);

        return $node instanceof BinaryOp\BooleanAnd
            ? new DecisionData([$node->left], $node->left, $right, self::constant('false'))
            : new DecisionData([$node->left], $node->left, self::constant('true'), $right);
    }

    /**
     * Ends a branch the left operand decides.
     *
     * @param string $name Boolean constant.
     * @return OutcomeData Constant outcome.
     */
    private static function constant(string $name): OutcomeData
    {
        return new OutcomeData(new Expr\ConstFetch(new Name($name)));
    }
}
