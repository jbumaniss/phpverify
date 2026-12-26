<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Loop;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\InitializationEnum;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\AbstractOpaqueType;

/**
 * One loop abstracted by its invariant: checks it on entry, provides the state at the head of an arbitrary iteration and checks every edge back to the head.
 *
 * Variables the loop may modify, as its handlers declare, get fresh solver constants within their integer domain at
 * the head; every other variable keeps its value. The invariant is assumed there, so one symbolic iteration covers
 * every iteration. A modified variable without a value at entry is potentially initialized at the head: it may hold a
 * value from an earlier iteration. Each edge back to the head must keep every head variable with its sort, keep every
 * undeclared variable's exact value and initialization state, re-establish the invariant and, for termination,
 * decrease the measure from a non-negative value.
 */
final class LoopIteration
{
    /**
     * @param Stmt $loop Loop statement.
     * @param ExecutionContextInterface $context Context of the body.
     * @param SymbolicStateData $head State at the head of an arbitrary iteration, assuming the invariant.
     * @param array<string, true> $modified Modified variables that have a value at the head.
     * @param ExpressionData|null $measure Termination measure at the head; null when none is declared or it cannot be compiled.
     * @param (\Closure(SymbolicStateData): ExpressionData)|null $intrinsic Measure of a loop that terminates by construction, used when none is declared.
     * @param HeapData|null $entryHeap Object state where the loop is entered, or null where none is modelled.
     */
    private function __construct(
        private readonly Stmt $loop,
        private readonly ExecutionContextInterface $context,
        private readonly SymbolicStateData $head,
        private readonly array $modified,
        private readonly ?ExpressionData $measure,
        private readonly ?\Closure $intrinsic,
        private readonly ?HeapData $entryHeap = null,
    ) {}

    /**
     * Checks the invariant where the loop is entered and builds the state at the head of an arbitrary iteration.
     *
     * @param Stmt $loop Loop statement.
     * @param SymbolicStateData $entry State entering the loop head for the first time.
     * @param list<string> $modified Variables the handlers of the repeated parts declare they may change, including in nested loops.
     * @param ExecutionContextInterface $context Context of the body.
     * @param (\Closure(SymbolicStateData): ExpressionData)|null $intrinsic Measure of a loop that terminates by construction, such as foreach, used when the loop declares none; null requires a declared measure.
     * @return self|null Abstracted loop, or null when the path reads an undefined variable in a loop annotation.
     * @throws UnsupportedException When loops or the annotations are unsupported.
     */
    public static function begin(Stmt $loop, SymbolicStateData $entry, array $modified, ExecutionContextInterface $context, ?\Closure $intrinsic = null): ?self
    {
        $loops = $context->loops();
        if (!self::establish($loop, $entry, ObligationEnum::LoopInvariantInitialization, $context)) {
            return null;
        }

        [$heap, $iterationFacts] = $entry->heap === null ? [null, SmtBuilder::true()] : $context->heaps()->abstractLoop($loop, $entry->heap);
        $head = $heap === null ? $entry : $entry->withHeap($heap)->assuming($iterationFacts);
        $havocked = [];
        foreach ($modified as $name) {
            $value = $entry->variables[$name] ?? null;
            if ($value === null || $value->sort instanceof AbstractOpaqueType) {
                $head = $head->withPotential([$name]);
                continue;
            }

            $symbol = $loops->contracts()->fresh($name, $value->sort);
            $havocked[$name] = true;
            $head = $head
                ->assuming($value->sort->domain($symbol, $loops->integers()))
                ->assuming($heap === null ? SmtBuilder::true() : $context->heaps()->objectFacts(new ExpressionData($value->sort, $symbol), $heap))
                ->withVariable($name, new ExpressionData($value->sort, $symbol));
        }

        $invariant = self::compile($head, $context, static fn (): ExpressionData => $loops->contracts()->invariant($loop, $head->variables));
        if ($invariant === null) {
            return null;
        }

        $head = $head->assuming($invariant->term);
        $declared = $loops->contracts()->hasVariant($loop);
        $measure = match (true) {
            $declared => self::compile($head, $context, static fn (): ExpressionData => $loops->contracts()->variant($loop, $head->variables)),
            $intrinsic !== null => $intrinsic($head),
            default => null,
        };

        return new self($loop, $context, $head, $havocked, $measure, $declared ? null : $intrinsic, $entry->heap);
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
     * Checks a state returning to the loop head: its frame, invariant preservation and measure decrease.
     *
     * @param SymbolicStateData $state State about to re-enter the loop head.
     * @throws UnsupportedException When a head variable is removed, changes its sort, or changes its value without being declared modified, or a variable's initialization state changes without being declared.
     */
    public function back(SymbolicStateData $state): void
    {
        $this->requireHeapFramed($state);
        foreach ($this->head->variables as $name => $atHead) {
            $value = self::converted($state->variables[$name] ?? null, $atHead);
            $this->requireFramed($name, $atHead, $value);
            $state = $value === null ? $state : $state->withVariable($name, $value);
        }

        $this->requireInitializationFramed($state);

        self::establish($this->loop, $state, ObligationEnum::LoopInvariantPreservation, $this->context);
        $this->decrease($state);
    }

    /**
     * Converts a value returning to the head to the head variable's type when that type accepts it, as `array<int>`
     * accepts the empty array and `?int` an `int`; other values are returned unchanged.
     *
     * @param ExpressionData|null $value Value returning to the head; null when removed.
     * @param ExpressionData $atHead Value at the head.
     * @return ExpressionData|null Value of the head type where possible.
     */
    private static function converted(?ExpressionData $value, ExpressionData $atHead): ?ExpressionData
    {
        return $value !== null && !$value->sort->equals($atHead->sort) && $value->convertsTo($atHead->sort) ? $value->convertTo($atHead->sort) : $value;
    }

    /**
     * Requires a head variable to be representable by the head state when it returns there.
     *
     * A declared modified variable may take any value of its sort; any other variable must keep its exact value,
     * so a handler changing a variable it does not declare makes the loop unsupported instead of unsound.
     *
     * @param string $name Variable name.
     * @param ExpressionData $atHead Value at the head.
     * @param ExpressionData|null $value Value returning to the head; null when removed.
     * @throws UnsupportedException When the head state cannot represent the returning value.
     */
    private function requireFramed(string $name, ExpressionData $atHead, ?ExpressionData $value): void
    {
        $problem = match (true) {
            $value === null || !$value->sort->equals($atHead->sort) => "changes from {$atHead->sort->name()} to " . ($value?->sort->name() ?? 'no value'),
            isset($this->modified[$name]), $value->term === $atHead->term => null,
            default => 'changes without being declared modified',
        };
        if ($problem !== null) {
            throw new UnsupportedException("Unsupported loop: \${$name} {$problem} in an iteration.");
        }
    }

    /**
     * Requires an iteration of a loop whose head keeps the entry's object state to leave object state unchanged.
     *
     * A head with abstracted storage admits every state the frame allows, so only an iteration the effect analysis
     * judged free of object effects is checked here.
     *
     * @param SymbolicStateData $state State about to re-enter the loop head.
     * @throws UnsupportedException When such an iteration changes object state.
     */
    private function requireHeapFramed(SymbolicStateData $state): void
    {
        $atHead = $this->head->heap;
        if ($atHead !== null && $state->heap !== null && $this->entryHeap !== null && !$atHead->sameAs($this->entryHeap)) {
            $this->requireAbstracted($atHead, $state->heap);

            return;
        }
        if ($atHead !== $state->heap && ($atHead === null || $state->heap === null || !$atHead->sameAs($state->heap))) {
            throw new UnsupportedException('Unsupported loop: object state changes in an iteration.');
        }
    }

    /**
     * Requires an iteration to change only storage the head abstracts: allocation only where the counter is fresh,
     * and only properties whose storage is fresh.
     *
     * @param HeapData $atHead Object state at the head.
     * @param HeapData $returning Object state returning to the head.
     * @throws UnsupportedException When the iteration changes state the head keeps.
     */
    private function requireAbstracted(HeapData $atHead, HeapData $returning): void
    {
        $entry = $this->entryHeap ?? throw new \LogicException('No entry heap.');
        $allocation = $returning->next === $atHead->next || $atHead->next !== $entry->next;
        $storage = array_diff_key($returning->values, $atHead->values) === [] && array_diff_key($returning->initialized, $atHead->initialized) === [];
        if (!$allocation || !$storage) {
            throw new UnsupportedException('Unsupported loop: object state changes in an iteration that the loop head does not abstract.');
        }
    }

    /**
     * Requires every variable without a value at the head to be representable by the head state when it returns there.
     *
     * A potentially initialized head variable admits any state. A definitely uninitialized one must stay so, since
     * the head state would otherwise prove its absence in iterations where it exists; a handler introducing a variable
     * it does not declare therefore makes the loop unsupported instead of unsound.
     *
     * @param SymbolicStateData $state State about to re-enter the loop head.
     * @throws UnsupportedException When a variable definitely uninitialized at the head is not so on return.
     */
    private function requireInitializationFramed(SymbolicStateData $state): void
    {
        $names = array_diff([...$state->listed(), ...$this->head->listed()], array_keys($this->head->variables));
        if ($state->unlisted !== $this->head->unlisted && $this->head->unlisted === InitializationEnum::Uninitialized) {
            throw new UnsupportedException('Unsupported loop: an iteration loses which variables are uninitialized.');
        }

        foreach (array_unique($names) as $name) {
            $atHead = $this->head->initialization($name);
            $returning = $state->initialization($name);
            if ($atHead === InitializationEnum::Uninitialized && $returning !== $atHead) {
                throw new UnsupportedException("Unsupported loop: \${$name} becomes {$returning->description()} in an iteration without being declared modified.");
            }
        }
    }

    /**
     * Records that the measure may fail to decrease from a non-negative value on the way back to the head.
     *
     * Without a measure, termination cannot be established for any iteration that returns to the head. A declared
     * measure takes precedence over an intrinsic one.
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

        $next = $this->intrinsic !== null
            ? ($this->intrinsic)($state)
            : self::compile($state, $this->context, fn (): ExpressionData => $contracts->variant($this->loop, $state->variables));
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
        $annotation = $context->obligations()->initialized($state->path, static fn (): ExpressionData => $context->heaps()->within($state->heap, $compilation));
        if ($annotation !== null) {
            $context->obligations()->requireSafe(ObligationEnum::ContractDefinedness, $state->path, $annotation);
        }

        return $annotation;
    }
}
