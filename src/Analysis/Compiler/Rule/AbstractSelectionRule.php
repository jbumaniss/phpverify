<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PHPVerify\Analysis\Data\DecisionData;
use PHPVerify\Analysis\Data\OutcomeData;

/**
 * Base of rules comparing one subject, evaluated once, with conditions evaluated in order until one equals it.
 */
abstract class AbstractSelectionRule extends AbstractConditionalRule
{
    /**
     * Builds the test deciding whether a condition selects its outcome.
     *
     * @param Expr $subject Evaluated subject.
     * @param Expr $condition Evaluated condition.
     * @return Expr Comparison of the two.
     */
    abstract protected function comparison(Expr $subject, Expr $condition): Expr;

    /**
     * Describes the selection.
     *
     * @param Expr $subject Subject.
     * @param list<array{Expr, OutcomeData}> $choices Conditions in evaluation order, each with the outcome it selects.
     * @param OutcomeData $fallback Outcome when no condition equals the subject.
     * @param list<Expr> $added Outcomes the source does not write.
     * @return DecisionData First step: evaluation of the subject.
     */
    protected function selection(Expr $subject, array $choices, OutcomeData $fallback, array $added = []): DecisionData
    {
        $next = $fallback;
        foreach (array_reverse($choices) as [$condition, $selected]) {
            $next = new DecisionData([$condition], $this->comparison($subject, $condition), $selected, $next);
        }

        return new DecisionData([$subject], new Expr\ConstFetch(new Name('true')), $next, $next, $added);
    }
}
