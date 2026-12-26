<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Enum\OutcomeEnum;
use PHPVerify\Analysis\Enum\SortEnum;

/**
 * The end of one branch of a conditional expression: the expression giving the result there, or a throw giving none.
 */
final readonly class OutcomeData
{
    /**
     * @param Expr $expression Expression of the branch.
     * @param OutcomeEnum $kind How it gives the result.
     */
    public function __construct(public Expr $expression, public OutcomeEnum $kind = OutcomeEnum::Value) {}

    /**
     * Derives the conditional's value from the expression's.
     *
     * @param ExpressionData $value Value of the expression.
     * @return ExpressionData|null Result, or null when the value's type shows that the branch is never taken.
     */
    public function result(ExpressionData $value): ?ExpressionData
    {
        return match ($this->kind) {
            OutcomeEnum::Value => $value,
            OutcomeEnum::Truth => new ExpressionData(SortEnum::Bool, $value->truth(), $value->safe),
            OutcomeEnum::Present => $value->sort->withoutNull($value)?->withoutSafety(),
        };
    }
}
