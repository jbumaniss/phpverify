<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Data\DecisionData;
use PHPVerify\Analysis\Data\OutcomeData;
use PHPVerify\Analysis\Enum\OutcomeEnum;

/**
 * Compiles `$condition ? $a : $b` and `$value ?: $fallback`, whose value is evaluated once and is not null where it is truthy.
 */
class TernaryRule extends AbstractConditionalRule
{
    /**
     * Accepts conditional operators.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for full and shorthand ternaries.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\Ternary;
    }

    /** @inheritDoc */
    public function decision(Expr $node): DecisionData
    {
        assert($node instanceof Expr\Ternary);
        $whenTrue = $node->if === null ? new OutcomeData($node->cond, OutcomeEnum::Present) : new OutcomeData($node->if);

        return new DecisionData([$node->cond], $node->cond, $whenTrue, new OutcomeData($node->else));
    }
}
