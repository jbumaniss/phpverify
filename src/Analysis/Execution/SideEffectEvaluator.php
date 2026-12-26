<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Scalar;
use PHPVerify\Analysis\Call\CallResolverInterface;
use PHPVerify\Analysis\Call\ObjectCallResolverInterface;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\Rule\CallResultRule;
use PHPVerify\Analysis\Compiler\Rule\PropertyFetchRule;
use PHPVerify\Analysis\Compiler\Rule\UpdateValueRule;
use PHPVerify\Analysis\Data\CallInstanceData;
use PHPVerify\Analysis\Data\CompletionData;
use PHPVerify\Analysis\Data\DecisionData;
use PHPVerify\Analysis\Data\EvaluationData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\OutcomeData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Data\UpdateScanData;
use PHPVerify\Analysis\Enum\InitializationEnum;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Enum\OutcomeEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\Completion\CompletionStack;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\NullType;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\OffsetWritableInterface;
use PHPVerify\Analysis\Type\ThrowableType;

/**
 * Evaluates expressions containing assignments, compound assignments, increments, calls and throws in PHP evaluation order.
 *
 * Effects are reached only through operands their rules declare: as always evaluated (EvaluationOrderInterface) or
 * by a decision (ConditionalEvaluationInterface), each of whose branches continues on its own path. Each update is applied as an assignment whose value the expression compiler
 * computes, so arithmetic and overflow have a single implementation, and its result is bound for
 * UpdateValueRule. Each call is applied through the call resolver: its precondition becomes an obligation,
 * and its result, bound for CallResultRule, is assumed to satisfy the callee's contract. Expressions whose
 * value would depend on PHP's operand fetch order are rejected. Side-effect-free evaluation goes through the
 * compiler's validated entry point instead.
 */
final class SideEffectEvaluator
{
    /**
     * @param ExpressionCompiler $compiler Program compiler: scans and compiles expressions, its rules declare evaluation order and its policies bound targets.
     * @param ExplorationBudget $budget Step budget each applied update, call and conditional branch spends.
     * @param CompletionStack $completions Enclosing constructs receiving the exceptions calls and throw expressions raise.
     * @param CallResolverInterface|null $calls Contracts of callees; null makes every resolver call unsupported.
     * @param SymbolicSizeBudget $size Budget charged for what updates and calls add to a state.
     */
    public function __construct(
        private readonly ExpressionCompiler $compiler,
        private readonly ExplorationBudget $budget,
        private readonly CompletionStack $completions,
        private readonly ?CallResolverInterface $calls = null,
        private readonly SymbolicSizeBudget $size = new SymbolicSizeBudget(),
    ) {}

    /**
     * Compiles an expression that must not change variables, recording a read of an undefined variable.
     *
     * @param Expr $expression Expression to compile.
     * @param SymbolicStateData $state State providing variables and the path condition.
     * @param ProofObligationCollector $obligations Collector receiving initialization obligations.
     * @return ExpressionData|null Compiled expression, or null when the path reads an undefined variable.
     * @throws UnsupportedException When the expression contains an update, or exceeds a limit or the supported subset.
     */
    public function evaluateWithoutEffects(Expr $expression, SymbolicStateData $state, ProofObligationCollector $obligations): ?ExpressionData
    {
        return $this->guarded(fn (): ExpressionData => $this->compiler->compileSideEffectFree($expression, $state->variables), $state, $obligations);
    }

    /**
     * Applies the expression's effects to the state and compiles its value, on every path PHP may take through it.
     *
     * An exception thrown on the way completes its path through the completion stack and gives no evaluation.
     *
     * @param Expr $expression Expression to evaluate.
     * @param SymbolicStateData $state State before evaluation.
     * @param ProofObligationCollector $obligations Collector receiving safety and initialization obligations.
     * @return list<EvaluationData> State and value of each path that completes; empty when each throws or reads an undefined variable.
     * @throws UnsupportedException For an unsupported or order-dependent update, or when a limit is exceeded.
     */
    public function evaluations(Expr $expression, SymbolicStateData $state, ProofObligationCollector $obligations): array
    {
        $scan = $this->compiler->scan($expression);
        OperandOrder::assertIndependent($expression, $scan);
        $this->assertPropertyWritesStandAlone($expression, $scan);

        $results = [];
        $evaluations = [];
        foreach ($this->walk($expression, $scan->withBranching($this->branching($expression, $scan, $state)), $state, $results, $obligations) as $evaluated) {
            $value = UpdateValueRule::isUpdate($expression) || $this->compiler->isCall($expression)
                ? $evaluated->variables[UpdateValueRule::resultName($expression)]
                : $this->compileScanned($expression, $evaluated, $obligations);
            $evaluations = $value === null ? $evaluations : [...$evaluations, new EvaluationData($evaluated->withoutVariables($results), $value)];
        }

        return $evaluations;
    }

    /**
     * Finds the conditional expressions an unassigned variable makes necessary to follow path by path, although they
     * have no effects: PHP reads the variable only where its operand is evaluated.
     *
     * @param Expr $expression Scanned expression.
     * @param UpdateScanData $scan Its scan.
     * @param SymbolicStateData $state State before evaluation.
     * @return array<int, true> Object ids of these expressions and of the nodes containing them.
     */
    private function branching(Expr $expression, UpdateScanData $scan, SymbolicStateData $state): array
    {
        $unassigned = array_values(array_filter(
            array_map(strval(...), array_keys($scan->occurrences)),
            static fn (string $name): bool => !isset($state->variables[$name]),
        ));
        $ids = [];
        if ($unassigned !== []) {
            $this->markBranching($expression, $scan, $unassigned, $ids);
        }

        return $ids;
    }

    /**
     * Marks a node containing or being a conditional expression with an unassigned variable in an outcome.
     *
     * @param Node $node Node to inspect.
     * @param UpdateScanData $scan Scan of the whole expression.
     * @param list<string> $unassigned Names of unassigned variables.
     * @param array<int, true> $ids Object ids marked so far.
     */
    private function markBranching(Node $node, UpdateScanData $scan, array $unassigned, array &$ids): void
    {
        $marked = count($ids);
        foreach (ExpressionCompiler::children($node) as $child) {
            $this->markBranching($child, $scan, $unassigned, $ids);
        }

        $outcomes = $scan->decision($node)?->outcomes(OutcomeEnum::Value, OutcomeEnum::Truth) ?? [];
        if (count($ids) > $marked || array_filter($outcomes, static fn (Expr $outcome): bool => OperandOrder::mentions($outcome, $unassigned)) !== []) {
            $ids[spl_object_id($node)] = true;
        }
    }

    /**
     * Lists the variables evaluating an expression may change: the local targets of its updates.
     *
     * Updates of other targets are rejected when evaluated, and calls change no variable of the caller.
     *
     * @param Expr $expression Expression to inspect.
     * @return list<string> Variable names without the dollar sign.
     * @throws UnsupportedException When the expression exceeds the node limit or contains an unsupported effect.
     */
    public function modifiedVariables(Expr $expression): array
    {
        $targets = array_map(static fn (array $update): ?string => $update[1], $this->compiler->scan($expression)->updates);

        return array_values(array_unique(array_filter($targets, static fn (?string $target): bool => $target !== null)));
    }

    /**
     * Compiles part of an expression already validated by evaluate()'s scan; update results are bound in the state.
     *
     * @param Expr $expression Scanned expression or sub-expression.
     * @param SymbolicStateData $state State binding variables and update results.
     * @param ProofObligationCollector $obligations Collector receiving initialization obligations.
     * @return ExpressionData|null Compiled expression, or null when the path reads an undefined variable.
     */
    private function compileScanned(Expr $expression, SymbolicStateData $state, ProofObligationCollector $obligations): ?ExpressionData
    {
        return $this->guarded(fn (): ExpressionData => $this->compiler->compile($expression, $state->variables), $state, $obligations);
    }

    /**
     * Runs a compilation, turning a read of an undefined variable into an initialization obligation on the path.
     *
     * @param \Closure(): ExpressionData $compilation Compilation to run.
     * @param SymbolicStateData $state State whose path reaches the read.
     * @param ProofObligationCollector $obligations Collector receiving the obligation.
     * @return ExpressionData|null Compiled expression, or null when an undefined variable is read.
     */
    private function guarded(\Closure $compilation, SymbolicStateData $state, ProofObligationCollector $obligations): ?ExpressionData
    {
        return $obligations->initialized($state->path, fn (): ExpressionData => $this->compiler->inScope($state, $compilation));
    }

    /**
     * Applies the effects of a node in evaluation order, descending only into declared operands.
     *
     * @param Expr $node Node to evaluate.
     * @param UpdateScanData $scan Scanned expression.
     * @param SymbolicStateData $state State before the node.
     * @param list<string> $results Names of bound results.
     * @param ProofObligationCollector $obligations Collector receiving safety and initialization obligations.
     * @return list<SymbolicStateData> States after the node, one per path completing normally.
     * @throws UnsupportedException When an effect lies outside the operands the node's rule declares, or a call is unsupported.
     */
    private function walk(Expr $node, UpdateScanData $scan, SymbolicStateData $state, array &$results, ProofObligationCollector $obligations): array
    {
        $decision = $scan->decision($node);

        return match (true) {
            !$scan->needsWalk($node), isset($state->variables[ExpressionCompiler::evaluatedName($node)]) => [$state],
            $node instanceof Expr\Throw_ => $this->throw($node, $scan, $state, $results, $obligations),
            UpdateValueRule::isUpdate($node) => $this->update($node, $scan, $state, $results, $obligations),
            $decision !== null => $this->conditional($node, $decision, $scan, $state, $results, $obligations),
            default => $this->operands($node, $scan, $state, $results, $obligations),
        };
    }

    /**
     * Continues every state with the next part of an evaluation.
     *
     * @param list<SymbolicStateData> $states States before the part.
     * @param \Closure(SymbolicStateData): list<SymbolicStateData> $next Evaluates the part from one state.
     * @return list<SymbolicStateData> States after it.
     */
    private static function forEach(array $states, \Closure $next): array
    {
        return array_merge(...array_map($next, $states));
    }

    /**
     * Evaluates the operands of an update in PHP's order, then applies it.
     *
     * @param Expr $node Update.
     * @param UpdateScanData $scan Scanned expression.
     * @param SymbolicStateData $state State before the update.
     * @param list<string> $results Names of bound results.
     * @param ProofObligationCollector $obligations Collector receiving safety and initialization obligations.
     * @return list<SymbolicStateData> States after the update.
     * @throws UnsupportedException For an unsupported update.
     */
    private function update(Expr $node, UpdateScanData $scan, SymbolicStateData $state, array &$results, ProofObligationCollector $obligations): array
    {
        $assigns = $node instanceof Expr\Assign || $node instanceof Expr\AssignOp;
        $offsets = $assigns && $scan->needsWalk($node->expr) ? self::offsetsOf($node->var) : [];
        if (!$this->holdAll($offsets, $state, $results, $obligations)) {
            return [];
        }

        $states = $assigns ? $this->walk($node->expr, $scan, $state, $results, $obligations) : [$state];

        return self::forEach($states, function (SymbolicStateData $state) use ($node, &$results, $obligations): array {
            return $this->apply($node, $state, $results, $obligations) ? [$state] : [];
        });
    }

    /**
     * Evaluates the operands a node always evaluates, then applies the node when it is a call.
     *
     * @param Expr $node Node other than an update, a throw or a conditional expression.
     * @param UpdateScanData $scan Scanned expression.
     * @param SymbolicStateData $state State before the node.
     * @param list<string> $results Names of bound results.
     * @param ProofObligationCollector $obligations Collector receiving safety and initialization obligations.
     * @return list<SymbolicStateData> States after the node.
     * @throws UnsupportedException When an effect lies outside the declared operands, or the call is unsupported.
     */
    private function operands(Expr $node, UpdateScanData $scan, SymbolicStateData $state, array &$results, ProofObligationCollector $obligations): array
    {
        $call = $this->compiler->isCall($node);
        $operands = $this->evaluationOrder($node);
        $this->assertCovered($node, $operands, $call ? 1 : 0, $scan);

        $states = [$state];
        foreach ($operands as $index => $operand) {
            $held = array_filter(array_slice($operands, $index + 1), $scan->needsWalk(...)) !== [];
            $states = self::forEach($states, function (SymbolicStateData $state) use ($operand, $held, $scan, &$results, $obligations): array {
                return $held
                    ? $this->settle($operand, $scan, $state, $results, $obligations)
                    : $this->walk($operand, $scan, $state, $results, $obligations);
            });
        }

        return !$call ? $states : self::forEach($states, function (SymbolicStateData $state) use ($node, &$results, $obligations): array {
            return $this->call($node, $state, $results, $obligations) ? [$state] : [];
        });
    }

    /**
     * Requires every effect below a node to lie in an operand that is evaluated, so that none is discarded.
     *
     * @param Expr $node Node.
     * @param list<Expr> $operands Operands its rule declares.
     * @param int $own Effects of the node itself.
     * @param UpdateScanData $scan Scanned expression.
     * @throws UnsupportedException When an effect lies elsewhere.
     */
    private function assertCovered(Expr $node, array $operands, int $own, UpdateScanData $scan): void
    {
        if (array_sum(array_map($scan->updatesIn(...), $operands)) + $own !== $scan->updatesIn($node)) {
            throw new UnsupportedException("Unsupported update or call in {$node->getType()}: its rule declares no evaluation of that operand.");
        }
    }

    /**
     * Evaluates an operand and holds its value, which later effects and evaluations no longer change.
     *
     * @param Expr $operand Operand.
     * @param UpdateScanData $scan Scanned expression.
     * @param SymbolicStateData $state State before the operand.
     * @param list<string> $results Names of bound results.
     * @param ProofObligationCollector $obligations Collector receiving safety and initialization obligations.
     * @return list<SymbolicStateData> States holding the value.
     */
    private function settle(Expr $operand, UpdateScanData $scan, SymbolicStateData $state, array &$results, ProofObligationCollector $obligations): array
    {
        return self::forEach($this->walk($operand, $scan, $state, $results, $obligations), function (SymbolicStateData $state) use ($operand, &$results, $obligations): array {
            return $this->hold($operand, $state, $results, $obligations) ? [$state] : [];
        });
    }

    /**
     * Follows every branch of a conditional expression, binding its value on each path.
     *
     * @param Expr $node Conditional expression.
     * @param DecisionData $decision How PHP evaluates it.
     * @param UpdateScanData $scan Scanned expression.
     * @param SymbolicStateData $state State before the expression.
     * @param list<string> $results Names of bound results.
     * @param ProofObligationCollector $obligations Collector receiving safety and initialization obligations.
     * @return list<SymbolicStateData> States of the branches giving a value, bound under ExpressionCompiler::evaluatedName().
     * @throws UnsupportedException When the decision omits an operand with effects, or a limit is exceeded.
     */
    private function conditional(Expr $node, DecisionData $decision, UpdateScanData $scan, SymbolicStateData $state, array &$results, ProofObligationCollector $obligations): array
    {
        $this->assertCovered($node, $decision->evaluations(), 0, $scan);
        $name = ExpressionCompiler::evaluatedName($node);
        $results[] = $name;

        return $this->decide($decision, $name, $scan, $state, $results, $obligations);
    }

    /**
     * Follows one step of a conditional expression: its operands, then each branch its test may choose.
     *
     * @param DecisionData $decision Step.
     * @param string $name Name receiving the value of the whole expression.
     * @param UpdateScanData $scan Scanned expression.
     * @param SymbolicStateData $state State before the step.
     * @param list<string> $results Names of bound results.
     * @param ProofObligationCollector $obligations Collector receiving safety and initialization obligations.
     * @return list<SymbolicStateData> States holding the value.
     * @throws UnsupportedException When a limit is exceeded.
     */
    private function decide(DecisionData $decision, string $name, UpdateScanData $scan, SymbolicStateData $state, array &$results, ProofObligationCollector $obligations): array
    {
        $states = [$state];
        foreach ($decision->evaluated as $operand) {
            $states = self::forEach($states, function (SymbolicStateData $state) use ($operand, $scan, &$results, $obligations): array {
                return $this->settle($operand, $scan, $state, $results, $obligations);
            });
        }

        return self::forEach($states, function (SymbolicStateData $state) use ($decision, $name, $scan, &$results, $obligations): array {
            $test = $this->compileScanned($decision->test, $state, $obligations);
            if ($test === null) {
                return [];
            }

            $tested = $state->withPath($obligations->assumeSafe($state->path, $test));
            $after = [];
            foreach ([[$test->truth(), $decision->whenTrue], [SmtBuilder::not($test->truth()), $decision->whenFalse]] as [$condition, $branch]) {
                if ($condition !== SmtBuilder::false()) {
                    $this->budget->spend();
                    $this->size->reserve(...($after === [] ? [] : [$tested->path]));
                    $chosen = $tested->assuming($condition);
                    $after = [...$after, ...($branch instanceof DecisionData
                        ? $this->decide($branch, $name, $scan, $chosen, $results, $obligations)
                        : $this->outcome($branch, $name, $scan, $chosen, $results, $obligations))];
                }
            }

            return $after;
        });
    }

    /**
     * Evaluates the outcome of a branch and binds the value it gives the conditional expression.
     *
     * @param OutcomeData $outcome Outcome.
     * @param string $name Name receiving the value.
     * @param UpdateScanData $scan Scanned expression.
     * @param SymbolicStateData $state State on the branch.
     * @param list<string> $results Names of bound results.
     * @param ProofObligationCollector $obligations Collector receiving safety and initialization obligations.
     * @return list<SymbolicStateData> States holding the value; none where the outcome throws or its type shows the branch is never taken.
     */
    private function outcome(OutcomeData $outcome, string $name, UpdateScanData $scan, SymbolicStateData $state, array &$results, ProofObligationCollector $obligations): array
    {
        $states = $outcome->kind === OutcomeEnum::Present ? [$state] : $this->walk($outcome->expression, $scan, $state, $results, $obligations);

        return self::forEach($states, function (SymbolicStateData $state) use ($outcome, $name, $obligations): array {
            $value = $this->compileScanned($outcome->expression, $state, $obligations);
            $result = $value === null ? null : $outcome->result($value);

            return $result === null ? [] : [$state->withPath($obligations->assumeSafe($state->path, $result))->withVariable($name, $result->withoutSafety())];
        });
    }

    /**
     * Completes each path with the exception a throw evaluates, keeping the effects of evaluating it.
     *
     * @param Expr\Throw_ $throw Throw expression.
     * @param UpdateScanData $scan Scanned expression.
     * @param SymbolicStateData $state State before the throw.
     * @param list<string> $results Names of bound results.
     * @param ProofObligationCollector $obligations Collector receiving safety and initialization obligations.
     * @return list<SymbolicStateData> Always empty: a throw gives no value.
     * @throws UnsupportedException When the thrown value is not a supported exception.
     */
    private function throw(Expr\Throw_ $throw, UpdateScanData $scan, SymbolicStateData $state, array &$results, ProofObligationCollector $obligations): array
    {
        foreach ($this->walk($throw->expr, $scan, $state, $results, $obligations) as $evaluated) {
            $value = $this->compileScanned($throw->expr, $evaluated, $obligations);
            if ($value !== null) {
                $exception = $value->sort instanceof ThrowableType
                    ? $value->sort
                    : throw new UnsupportedException("Unsupported throw of {$value->sort->name()}: only supported exceptions can be thrown.");
                $this->completions->complete(CompletionData::throw(
                    $evaluated->withPath($obligations->assumeSafe($evaluated->path, $value))->withoutVariables($results),
                    $exception,
                ));
            }
        }

        return [];
    }

    /**
     * Binds an operand's value in the current state, before later operands' effects change the object state it reads.
     *
     * @param Expr $operand Evaluated operand.
     * @param SymbolicStateData $state State, binding the value under ExpressionCompiler::evaluatedName().
     * @param list<string> $results Names of bound results.
     * @param ProofObligationCollector $obligations Collector receiving safety and initialization obligations.
     * @return bool False when the path reads an undefined variable.
     */
    private function hold(Expr $operand, SymbolicStateData &$state, array &$results, ProofObligationCollector $obligations): bool
    {
        $name = ExpressionCompiler::evaluatedName($operand);
        if (array_key_exists($name, $state->variables)) {
            return true;
        }

        $value = $this->compileScanned($operand, $state, $obligations);
        if ($value === null) {
            return false;
        }

        $results[] = $name;
        $state = $state->withPath($obligations->assumeSafe($state->path, $value))->withVariable($name, $value->withoutSafety());

        return true;
    }

    /**
     * Binds several operands' values in order.
     *
     * @param list<Expr> $operands Operands evaluated before the next effect.
     * @param SymbolicStateData $state State, binding each value.
     * @param list<string> $results Names of bound results.
     * @param ProofObligationCollector $obligations Collector receiving safety and initialization obligations.
     * @return bool False when the path reads an undefined variable.
     */
    private function holdAll(array $operands, SymbolicStateData &$state, array &$results, ProofObligationCollector $obligations): bool
    {
        foreach ($operands as $operand) {
            if (!$this->hold($operand, $state, $results, $obligations)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Lists the offsets of an element target, outermost first, which PHP evaluates before the assigned expression.
     *
     * @param Expr $target Assigned variable, element or property.
     * @return list<Expr> Offsets; appends have none.
     */
    private static function offsetsOf(Expr $target): array
    {
        $offsets = [];
        while ($target instanceof Expr\ArrayDimFetch) {
            $offsets = $target->dim === null ? $offsets : [$target->dim, ...$offsets];
            $target = $target->var;
        }

        return $offsets;
    }

    /**
     * Applies a call: requires the callee's precondition, completes the paths on which it throws, then binds a result
     * satisfying its contract.
     *
     * @param Expr $call Call whose arguments have been evaluated.
     * @param SymbolicStateData $state State, advanced past the call.
     * @param list<string> $results Names of bound effect results.
     * @param ProofObligationCollector $obligations Collector receiving safety, initialization and precondition obligations.
     * @return bool False when the path reads an undefined variable.
     * @throws UnsupportedException When no resolver is available, the resolver rejects the call or the step limit is exceeded.
     */
    private function call(Expr $call, SymbolicStateData &$state, array &$results, ProofObligationCollector $obligations): bool
    {
        $this->budget->spend();
        $calls = $this->calls ?? throw new UnsupportedException('Unsupported call: no callee contracts are available.');
        if (($call instanceof Expr\New_ || $call instanceof Expr\MethodCall) && !$this->compiler->functions()->bindsByPosition($call)) {
            throw new UnsupportedException("Unsupported arguments of {$call->getType()}: named and unpacked arguments are not supported.");
        }

        $arguments = [];
        foreach (CallResultRule::arguments($call) as $argument) {
            $value = $this->compileScanned($argument, $state, $obligations);
            if ($value === null) {
                return false;
            }

            $state = $state->withPath($obligations->assumeSafe($state->path, $value));
            $arguments[] = $value->withoutSafety();
        }

        $instance = $calls instanceof ObjectCallResolverInterface && $state->heap !== null
            ? $calls->instantiateIn($call, $arguments, $state)
            : $calls->instantiate($call, $arguments);
        $this->size->reserve($state->path, $instance->precondition, $instance->framed, $instance->assumption);
        $obligations->add(ObligationEnum::FrameCondition, SmtBuilder::and($state->path, $instance->precondition, SmtBuilder::not($instance->framed)));
        $obligations->add(ObligationEnum::ClassInvariant, SmtBuilder::and($state->path, SmtBuilder::not($instance->invariants)));
        $path = $obligations->assumeEstablished(ObligationEnum::CalleePrecondition, $state->path, $instance->precondition);
        $this->throwFrom($instance, $state->withPath($path)->withoutVariables($results));
        $results[] = UpdateValueRule::resultName($call);
        $state = $state
            ->withPath(SmtBuilder::and($path, $instance->assumption))
            ->withVariable(UpdateValueRule::resultName($call), $instance->result);
        $state = $instance->heap === null ? $state : $state->withHeap($instance->heap);

        return true;
    }

    /**
     * Completes one path per exception a call may throw: the updates evaluated before the call and the callee's
     * changes to objects remain, and the rest of the expression is not evaluated.
     *
     * @param CallInstanceData $instance Instantiated call.
     * @param SymbolicStateData $state State at the call, once its precondition holds, without partial results.
     * @throws UnsupportedException When the step limit is exceeded.
     */
    private function throwFrom(CallInstanceData $instance, SymbolicStateData $state): void
    {
        foreach ($instance->exceptions as $outcome) {
            $this->budget->spend();
            $this->size->reserve($state->path, $outcome->assumption);
            $thrown = $state->withPath(SmtBuilder::and($state->path, $outcome->assumption));
            $this->completions->complete(CompletionData::throw($outcome->heap === null ? $thrown : $thrown->withHeap($outcome->heap), $outcome->exception));
        }
    }

    /**
     * Returns the unconditionally evaluated operands declared by the rule compiling a node.
     *
     * @param Expr $node Node containing updates.
     * @return list<Expr> Operands in evaluation order; empty when the rule declares none.
     * @throws UnsupportedException When no rule supports the node.
     */
    private function evaluationOrder(Expr $node): array
    {
        $rule = $this->compiler->ruleFor($node);

        return $rule instanceof EvaluationOrderInterface ? $rule->evaluationOrder($node) : [];
    }

    /**
     * Assigns the update's new value to its variable or element and binds the update's result.
     *
     * @param Expr $update Update node whose operands have been evaluated.
     * @param SymbolicStateData $state State, advanced past the update.
     * @param list<string> $results Names of bound update results.
     * @param ProofObligationCollector $obligations Collector receiving safety and initialization obligations.
     * @return bool False when the path reads an undefined variable.
     * @throws UnsupportedException For a reference or null-coalescing assignment, an unsupported target, or when the step limit is exceeded.
     */
    private function apply(Expr $update, SymbolicStateData &$state, array &$results, ProofObligationCollector $obligations): bool
    {
        $this->budget->spend();
        if ($update->var instanceof Expr\PropertyFetch) {
            return $this->writeProperty($update, $update->var, $state, $results, $obligations);
        }

        $target = $this->target($update);
        $assigned = match (true) {
            $update instanceof Expr\Assign => $update->expr,
            $update instanceof Expr\AssignOp => self::binary($update),
            $update instanceof Expr\PreInc, $update instanceof Expr\PostInc => new BinaryOp\Plus($update->var, new Scalar\Int_(1)),
            $update instanceof Expr\PreDec, $update instanceof Expr\PostDec => new BinaryOp\Minus($update->var, new Scalar\Int_(1)),
            default => throw new UnsupportedException('Unsupported update expression: ' . $update->getType()),
        };
        $postfix = $update instanceof Expr\PostInc || $update instanceof Expr\PostDec;
        [$scope, $shared] = self::aliased($update->var, $target, $state);
        $previous = $postfix ? $this->compileScanned($update->var, $scope, $obligations) : null;
        $value = $this->compileScanned($assigned, $scope, $obligations);
        $stored = $value === null ? null : $this->stored($update->var, $value->withoutSafety(), $scope, $obligations);
        if ($value === null || $stored === null || ($postfix && $previous === null)) {
            return false;
        }

        [$previous, $value, $stored] = array_map($shared, [$previous, $value, $stored]);
        $this->size->reserve($value->term, $stored->term);

        $results[] = UpdateValueRule::resultName($update);
        $state = $state
            ->withPath($obligations->assumeSafe($obligations->assumeSafe($state->path, $value), $stored))
            ->withVariable($target, $stored->withoutSafety())
            ->withVariable(UpdateValueRule::resultName($update), $previous?->withoutSafety() ?? $value->withoutSafety());

        return true;
    }

    /**
     * Stores a value into a property of an object, as a whole-property assignment.
     *
     * The property's set visibility must admit the analysed code, whether or not the object is new. The write is safe
     * where the receiver is not null and a readonly property is still uninitialized. The object
     * must be new or declared by the function's modification targets, and a guarded property keeps its refinement,
     * so that objects of trusted classes stay well-formed at every step.
     *
     * @param Expr $update Assignment whose assigned expression has been evaluated.
     * @param Expr\PropertyFetch $target Assigned property.
     * @param SymbolicStateData $state State, advanced past the write.
     * @param list<string> $results Names of bound update results.
     * @param ProofObligationCollector $obligations Collector receiving safety and initialization obligations.
     * @return bool False when the path reads an undefined variable.
     * @throws UnsupportedException For compound updates, element writes, inaccessible or restricted properties, or values of another type.
     */
    private function writeProperty(Expr $update, Expr\PropertyFetch $target, SymbolicStateData &$state, array &$results, ProofObligationCollector $obligations): bool
    {
        if (!$update instanceof Expr\Assign || !$target->name instanceof Node\Identifier) {
            throw new UnsupportedException('Only plain assignments to named properties are supported.');
        }

        $receiver = $this->compileScanned($target->var, $state, $obligations);
        $value = $this->compileScanned($update->expr, $state, $obligations);
        if ($receiver === null || $value === null) {
            return false;
        }

        $heap = $state->heap ?? throw new UnsupportedException('Unsupported property write: object state is not available.');
        $property = PropertyFetchRule::writableProperty($receiver, $target->name->toString(), $this->compiler);
        $this->assertInvariantWritable($receiver, $property, $target);
        $reference = PropertyFetchRule::reference($receiver);
        $stored = $value->convertTo($property->type);
        $obligations->add(ObligationEnum::FrameCondition, SmtBuilder::and($state->path, $reference->safe, SmtBuilder::not($this->compiler->heaps()->allows($reference->term, $property))));
        if (!$property->externallyMutable) {
            $obligations->add(ObligationEnum::PropertyRefinement, SmtBuilder::and($state->path, SmtBuilder::not($property->refinement($stored->term))));
        }

        $writable = $property->readonly ? SmtBuilder::not($heap->isInitialized($property, $reference->term)) : SmtBuilder::true();
        $write = $stored->withSafety(SmtBuilder::and($reference->safe, $writable));
        $this->size->reserve($heap->values($property), $heap->initialization($property), $reference->term, $stored->term);
        $results[] = UpdateValueRule::resultName($update);
        $state = $state
            ->withPath($obligations->assumeSafe($state->path, $write))
            ->withHeap($heap->withStored($property, $reference->term, $stored->term))
            ->withVariable(UpdateValueRule::resultName($update), $stored->withoutSafety());

        return true;
    }

    /**
     * Requires a property an invariant reads to be written through `$this`, so that only a method running on an object
     * can break its invariant, which that method re-establishes before returning or calling out.
     *
     * @param ExpressionData $receiver Receiver of the write.
     * @param PropertyModelData $property Written property.
     * @param Expr\PropertyFetch $target Written property access.
     * @throws UnsupportedException When the property is constrained and the receiver is not `$this`.
     */
    private function assertInvariantWritable(ExpressionData $receiver, PropertyModelData $property, Expr\PropertyFetch $target): void
    {
        $class = ObjectType::of($receiver->sort)?->model();
        $self = $target->var instanceof Expr\Variable && $target->var->name === 'this';
        if ($class !== null && $class->constrains($property->name) && !$self) {
            throw new UnsupportedException("Unsupported write to {$property->slot()}: a property an invariant reads can only be written through \$this.");
        }
    }

    /**
     * Rejects property writes nested in larger expressions, whose other operands PHP may evaluate before or after the write.
     *
     * @param Expr $expression Evaluated expression.
     * @param UpdateScanData $scan Its scan.
     * @throws UnsupportedException When a property write is not the whole expression or its assigned expression writes a property.
     */
    private function assertPropertyWritesStandAlone(Expr $expression, UpdateScanData $scan): void
    {
        foreach ($scan->updates as [$update]) {
            if (UpdateValueRule::isUpdate($update) && ($update->var ?? null) instanceof Expr\PropertyFetch && $update !== $expression) {
                throw new UnsupportedException('Unsupported property write inside a larger expression: write the property in its own statement.');
            }
        }
    }

    /**
     * Binds the variable of an element update to one alias, so the update reads and rewrites it without copying its term.
     *
     * @param Expr $target Assigned variable or element.
     * @param string $name Name of the variable the target belongs to.
     * @param SymbolicStateData $state State before the update.
     * @return array{SymbolicStateData, \Closure(ExpressionData|null): (ExpressionData|null)} State binding the variable to the alias, and a function binding the alias in a compiled result.
     */
    private static function aliased(Expr $target, string $name, SymbolicStateData $state): array
    {
        $current = $state->variables[$name] ?? null;
        if (!$target instanceof Expr\ArrayDimFetch || $current === null || preg_match('/^[^\s()"]+$/', $current->term) === 1) {
            return [$state, static fn (?ExpressionData $data): ?ExpressionData => $data];
        }

        $alias = SmtBuilder::unusedName('r!', [$current->term]);
        $bind = static fn (?ExpressionData $data): ?ExpressionData => $data === null ? null : new ExpressionData(
            $data->sort,
            SmtBuilder::let($alias, $current->term, $data->term),
            SmtBuilder::let($alias, $current->term, $data->safe),
        );

        return [$state->withVariable($name, new ExpressionData($current->sort, $alias)), $bind];
    }

    /**
     * Builds the new value of the target's variable after storing a value into the target.
     *
     * Storing into an element of a variable that is uninitialized or null starts from the empty array, as PHP does;
     * an element below another element requires that element to exist.
     *
     * @param Expr $target Assigned variable or element.
     * @param ExpressionData $value Value to store.
     * @param SymbolicStateData $state State before the update.
     * @param ProofObligationCollector $obligations Collector receiving initialization obligations.
     * @return ExpressionData|null New value of the variable, safe where PHP stores without a warning; null when the path reads an undefined variable.
     * @throws UnsupportedException For offsets with effects, containers without offset writes or potentially initialized variables.
     */
    private function stored(Expr $target, ExpressionData $value, SymbolicStateData $state, ProofObligationCollector $obligations): ?ExpressionData
    {
        if (!$target instanceof Expr\ArrayDimFetch) {
            return $value;
        }

        $offset = $target->dim === null ? null : $this->offset($target->dim, $state, $obligations);
        $container = $this->container($target->var, $state, $obligations);
        $type = $container?->sort;
        if ($container === null || ($target->dim !== null && $offset === null)) {
            return null;
        }

        return $type instanceof OffsetWritableInterface
            ? $this->stored($target->var, $type->writeOffset($container, $offset, $value), $state, $obligations)
            : throw new UnsupportedException("Unsupported offset write to {$type->name()}.");
    }

    /**
     * Compiles the offset of an assignment target, which must not have effects.
     *
     * @param Expr $offset Offset expression.
     * @param SymbolicStateData $state State before the update.
     * @param ProofObligationCollector $obligations Collector receiving initialization obligations.
     * @return ExpressionData|null Offset value; null when the path reads an undefined variable.
     * @throws UnsupportedException When the offset contains an update or a call.
     */
    private function offset(Expr $offset, SymbolicStateData $state, ProofObligationCollector $obligations): ?ExpressionData
    {
        return $this->compiler->scan($offset)->updates === []
            ? $this->compileScanned($offset, $state, $obligations)
            : throw new UnsupportedException('Unsupported update or call in the offset of an assignment target.');
    }

    /**
     * Returns the current value of a container an element is stored into.
     *
     * @param Expr $container Container variable or element.
     * @param SymbolicStateData $state State before the update.
     * @param ProofObligationCollector $obligations Collector receiving initialization obligations.
     * @return ExpressionData|null Container value; the empty array for an uninitialized or null variable; null when the path reads an undefined variable.
     * @throws UnsupportedException For a potentially initialized variable.
     */
    private function container(Expr $container, SymbolicStateData $state, ProofObligationCollector $obligations): ?ExpressionData
    {
        $name = $container instanceof Expr\Variable && is_string($container->name) ? $container->name : null;
        if ($name === null) {
            return $this->compileScanned($container, $state, $obligations);
        }

        $value = $state->variables[$name] ?? null;

        return match (true) {
            $value !== null && !$value->sort instanceof NullType => $value,
            $value !== null, $state->initialization($name) === InitializationEnum::Uninitialized => new ExpressionData(ArrayType::empty(), PhpArraySmt::empty(ArrayType::empty()->value->smtSort())),
            default => throw UnsupportedException::potentiallyInitialized($name),
        };
    }

    /**
     * Returns the local variable an update changes, directly or through its elements.
     *
     * @param Node $update Update node.
     * @return string Variable name without the dollar sign.
     * @throws UnsupportedException When the target is not an ordinary local variable or an element of one.
     */
    private function target(Node $update): string
    {
        $name = $update instanceof Expr ? UpdateValueRule::targetName($update) : null;

        return $name !== null && $this->compiler->variables()->isLocal($name)
            ? $name
            : throw new UnsupportedException('Only assignments to local variables and their elements are supported.');
    }

    /**
     * Builds the binary operation a compound assignment applies to its variable.
     *
     * @param Expr\AssignOp $update Compound assignment.
     * @return BinaryOp Operation with the same operator over the variable and the assigned expression.
     * @throws UnsupportedException For ??=, which evaluates its operand conditionally.
     */
    private static function binary(Expr\AssignOp $update): BinaryOp
    {
        $class = BinaryOp::class . substr($update::class, strlen(Expr\AssignOp::class));

        return !$update instanceof Expr\AssignOp\Coalesce && is_a($class, BinaryOp::class, true)
            ? new $class($update->var, $update->expr)
            : throw new UnsupportedException('Unsupported update expression: ' . $update->getType());
    }
}
