<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Name;
use PHPVerify\Analysis\Data\DecisionData;
use PHPVerify\Analysis\Data\OutcomeData;

/**
 * Compiles match: the subject is evaluated once and compared by identity with each arm's conditions in order, and only
 * the selected arm's expression is evaluated.
 *
 * Without a default arm, a value no condition equals throws UnhandledMatchError.
 */
class MatchRule extends AbstractSelectionRule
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
        $choices = [];
        $default = null;
        foreach ($node->arms as $arm) {
            $selected = new OutcomeData($arm->body);
            $default = $arm->conds === null ? $selected : $default;
            $choices = [...$choices, ...array_map(static fn (Expr $condition): array => [$condition, $selected], $arm->conds ?? [])];
        }

        $unhandled = $default === null ? [$this->unhandled()] : [];

        return $this->selection($node->cond, $choices, $default ?? new OutcomeData($unhandled[0]), $unhandled);
    }

    /** @inheritDoc */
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
