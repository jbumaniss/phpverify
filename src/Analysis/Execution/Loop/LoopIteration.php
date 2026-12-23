<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Loop;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * One loop abstracted by its invariant: checks it on entry, provides the state at the head of an arbitrary iteration and checks every edge back to the head.
 *
 * Variables the loop may modify get fresh solver constants within their integer domain at the head; every other
 * variable keeps its value. The invariant is assumed there, so one symbolic iteration covers every iteration.
 * Each edge back to the head must re-establish the invariant, keep the sort of each modified variable and, for
 * termination, decrease the measure from a non-negative value. A variable first assigned inside the loop has no
 * value at the head or after the loop.
 */
final class LoopIteration
{
    /**
     * @param Stmt $loop Loop statement.
     * @param ExecutionContextInterface $context Context of the body.
     * @param SymbolicStateData $head State at the head of an arbitrary iteration, assuming the invariant.
     * @param array<string, SortEnum> $modified Sort of each modified variable that has a value at the head.
     * @param ExpressionData|null $measure Termination measure at the head; null when none is declared or it cannot be compiled.
     */
    private function __construct(
        private readonly Stmt $loop,
        private readonly ExecutionContextInterface $context,
        private readonly SymbolicStateData $head,
        private readonly array $modified,
        private readonly ?ExpressionData $measure,
    ) {}

    /**
     * Checks the invariant where the loop is entered and builds the state at the head of an arbitrary iteration.
     *
     * @param Stmt $loop Loop statement.
     * @param SymbolicStateData $entry State entering the loop head for the first time.
     * @param list<string> $modified Variables that the repeated part of the loop may update, including in nested loops.
     * @param ExecutionContextInterface $context Context of the body.
     * @return self|null Abstracted loop, or null when the path reads an undefined variable in a loop annotation.
     * @throws UnsupportedException When loops or the annotations are unsupported.
     */
    public static function begin(Stmt $loop, SymbolicStateData $entry, array $modified, ExecutionContextInterface $context): ?self
    {
        $loops = $context->loops();
        if (!self::establish($loop, $entry, ObligationEnum::LoopInvariantInitialization, $context)) {
            return null;
        }

        $head = $entry;
        $sorts = [];
        foreach ($modified as $name) {
            $value = $entry->variables[$name] ?? null;
            if ($value !== null) {
                $symbol = $loops->contracts()->fresh($name, $value->sort);
                $sorts[$name] = $value->sort;
                $head = $head
                    ->assuming($loops->integers()->domain($value->sort, $symbol))
                    ->withVariable($name, new ExpressionData($value->sort, $symbol));
            }
        }

        $invariant = self::compile($head, $context, static fn (): ExpressionData => $loops->contracts()->invariant($loop, $head->variables));
        if ($invariant === null) {
            return null;
        }

        $head = $head->assuming($invariant->term);
        $measure = $loops->contracts()->hasVariant($loop)
            ? self::compile($head, $context, static fn (): ExpressionData => $loops->contracts()->variant($loop, $head->variables))
            : null;

        return new self($loop, $context, $head, $sorts, $measure);
    }

    /**
     * Returns the state at the head of an arbitrary iteration.
     *
     * @return SymbolicStateData Head state assuming the invariant.
     */
    public function head(): SymbolicStateData
    {
        return $this->head;
    }

    /**
     * Checks a state returning to the loop head: types, invariant preservation and measure decrease.
     *
     * @param SymbolicStateData $state State about to re-enter the loop head.
     * @throws UnsupportedException When a modified variable changes its sort.
     */
    public function back(SymbolicStateData $state): void
    {
        foreach ($this->modified as $name => $sort) {
            $value = $state->variables[$name] ?? null;
            if ($value?->sort !== $sort) {
                throw new UnsupportedException("Unsupported loop: \${$name} changes from {$sort->value} to " . ($value?->sort->value ?? 'no value') . ' in an iteration.');
            }
        }

        self::establish($this->loop, $state, ObligationEnum::LoopInvariantPreservation, $this->context);
        $this->decrease($state);
    }

    /**
     * Records that the measure may fail to decrease from a non-negative value on the way back to the head.
     *
     * Without a measure, termination cannot be established for any iteration that returns to the head.
     *
     * @param SymbolicStateData $state State about to re-enter the loop head.
     */
    private function decrease(SymbolicStateData $state): void
    {
        $obligations = $this->context->obligations();
        $contracts = $this->context->loops()->contracts();
        if ($this->measure === null) {
            $obligations->add(ObligationEnum::LoopTermination, $state->path);

            return;
        }

        $next = self::compile($state, $this->context, fn (): ExpressionData => $contracts->variant($this->loop, $state->variables));
        if ($next !== null) {
            $decreases = SmtBuilder::and(
                SmtBuilder::apply('>=', $this->measure->term, SmtBuilder::integer(0)),
                SmtBuilder::apply('<', $next->term, $this->measure->term),
            );
            $obligations->add(ObligationEnum::LoopTermination, SmtBuilder::and($state->path, SmtBuilder::not($decreases)));
        }
    }

    /**
     * Records that the invariant may fail at a checkpoint.
     *
     * @param Stmt $loop Loop statement.
     * @param SymbolicStateData $state State at the checkpoint.
     * @param ObligationEnum $obligation Property the invariant establishes there.
     * @param ExecutionContextInterface $context Context of the body.
     * @return bool False when the path reads an undefined variable in the invariant.
     */
    private static function establish(Stmt $loop, SymbolicStateData $state, ObligationEnum $obligation, ExecutionContextInterface $context): bool
    {
        $invariant = self::compile($state, $context, static fn (): ExpressionData => $context->loops()->contracts()->invariant($loop, $state->variables));
        if ($invariant !== null && $invariant->term !== SmtBuilder::true()) {
            $context->obligations()->add($obligation, SmtBuilder::and($state->path, SmtBuilder::not($invariant->term)));
        }

        return $invariant !== null;
    }

    /**
     * Compiles a loop annotation at a checkpoint, requiring it to be well-defined there.
     *
     * @param SymbolicStateData $state State at the checkpoint.
     * @param ExecutionContextInterface $context Context of the body.
     * @param \Closure(): ExpressionData $compilation Compiles the annotation.
     * @return ExpressionData|null Annotation, or null when it reads an undefined variable.
     */
    private static function compile(SymbolicStateData $state, ExecutionContextInterface $context, \Closure $compilation): ?ExpressionData
    {
        $annotation = $context->obligations()->initialized($state->path, $compilation);
        if ($annotation !== null) {
            $context->obligations()->requireSafe(ObligationEnum::ContractDefinedness, $state->path, $annotation);
        }

        return $annotation;
    }
}
