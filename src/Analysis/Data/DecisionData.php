<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Enum\OutcomeEnum;

/**
 * One step of a conditional expression: operands PHP evaluates in order, then a test choosing how to continue.
 *
 * The steps of an expression form a tree whose leaves are its outcomes. An operand keeps the value of its first
 * evaluation in the test and in every later step, so it is never evaluated twice.
 */
final readonly class DecisionData
{
    /**
     * @param list<Expr> $evaluated Operands evaluated here, in order.
     * @param Expr $test Expression over evaluated operands, variables and constants whose truth decides; it must have no other effects.
     * @param DecisionData|OutcomeData $whenTrue Continuation where the test is truthy.
     * @param DecisionData|OutcomeData $whenFalse Continuation where it is falsy.
     * @param list<Expr> $added Expressions with effects among the outcomes of any step that the source does not write; only the first step lists them.
     */
    public function __construct(
        public array $evaluated,
        public Expr $test,
        public DecisionData|OutcomeData $whenTrue,
        public DecisionData|OutcomeData $whenFalse,
        private array $added = [],
    ) {}

    /**
     * Lists the expressions PHP evaluates although the source does not write them.
     *
     * @return list<Expr> Outcomes such as an implicit throw.
     */
    public function added(): array
    {
        return $this->added;
    }

    /**
     * Lists the operands evaluated before some test.
     *
     * @return list<Expr> Distinct operands of all steps.
     */
    public function operands(): array
    {
        return self::distinct(array_merge(...array_map(static fn (DecisionData $step): array => $step->evaluated, $this->steps())));
    }

    /**
     * Lists the expressions ending the branches in one way or in any way.
     *
     * @param OutcomeEnum ...$kinds Accepted kinds; none accepts all.
     * @return list<Expr> Distinct expressions.
     */
    public function outcomes(OutcomeEnum ...$kinds): array
    {
        $expressions = [];
        foreach ($this->steps() as $step) {
            foreach ([$step->whenTrue, $step->whenFalse] as $branch) {
                if ($branch instanceof OutcomeData && ($kinds === [] || in_array($branch->kind, $kinds, true))) {
                    $expressions[] = $branch->expression;
                }
            }
        }

        return self::distinct($expressions);
    }

    /**
     * Lists everything PHP may evaluate, each once: operands and the outcomes not evaluated before.
     *
     * @return list<Expr> Distinct expressions.
     */
    public function evaluations(): array
    {
        return self::distinct([...$this->operands(), ...$this->outcomes(OutcomeEnum::Value, OutcomeEnum::Truth)]);
    }

    /**
     * Lists what PHP evaluates only on some paths: everything but the operands of the first step.
     *
     * @return list<Expr> Distinct expressions.
     */
    public function conditional(): array
    {
        return array_values(array_udiff($this->evaluations(), $this->evaluated, static fn (Expr $a, Expr $b): int => spl_object_id($a) <=> spl_object_id($b)));
    }

    /**
     * Lists this step and every step below it, each once although several branches may continue with it.
     *
     * @return list<DecisionData> Steps, each before those below it.
     */
    private function steps(): array
    {
        $steps = [];
        $pending = [$this];
        while ($pending !== []) {
            $step = array_pop($pending);
            if ($step instanceof self && !isset($steps[spl_object_id($step)])) {
                $steps[spl_object_id($step)] = $step;
                array_push($pending, $step->whenFalse, $step->whenTrue);
            }
        }

        return array_values($steps);
    }

    /**
     * Drops repeated nodes, comparing by identity.
     *
     * @param list<Expr> $expressions Expressions.
     * @return list<Expr> Each node once, in order.
     */
    private static function distinct(array $expressions): array
    {
        $byId = [];
        foreach ($expressions as $expression) {
            $byId[spl_object_id($expression)] = $expression;
        }

        return array_values($byId);
    }
}
