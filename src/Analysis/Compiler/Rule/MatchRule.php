<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Name;
use PHPVerify\Analysis\Data\DecisionData;
use PHPVerify\Analysis\Data\OutcomeData;

/**
 * Compiles match: the subject is evaluated once and compared by identity with each arm's conditions in order, and only
 * the selected arm's expression is evaluated.
 *
 * Without a default arm, a value no condition equals throws UnhandledMatchError.
 */
class MatchRule extends AbstractConditionalRule
{
    /**
     * Accepts match expressions.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for match.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\Match_;
    }

    /** @inheritDoc */
    public function decision(Expr $node): DecisionData
    {
        assert($node instanceof Expr\Match_);
        $defaults = array_values(array_filter($node->arms, static fn (MatchArm $arm): bool => $arm->conds === null));
        $unhandled = $defaults === [] ? [$this->unhandled()] : [];
        $next = new OutcomeData($defaults === [] ? $unhandled[0] : $defaults[0]->body);
        foreach (array_reverse($node->arms) as $arm) {
            $selected = new OutcomeData($arm->body);
            foreach (array_reverse($arm->conds ?? []) as $condition) {
                $next = new DecisionData([$condition], $this->comparison($node->cond, $condition), $selected, $next);
            }
        }

        return new DecisionData([$node->cond], new Expr\ConstFetch(new Name('true')), $next, $next, $unhandled);
    }

    /**
     * Builds the test deciding whether an arm's condition selects it.
     *
     * @param Expr $subject Evaluated subject.
     * @param Expr $condition Evaluated condition.
     * @return Expr Identity comparison.
     */
    protected function comparison(Expr $subject, Expr $condition): Expr
    {
        return new BinaryOp\Identical($subject, $condition);
    }

    /**
     * Builds what PHP does when no arm matches.
     *
     * @return Expr\Throw_ Throw of UnhandledMatchError.
     */
    protected function unhandled(): Expr\Throw_
    {
        return new Expr\Throw_(new Expr\New_(new Name\FullyQualified(\UnhandledMatchError::class)));
    }
}
