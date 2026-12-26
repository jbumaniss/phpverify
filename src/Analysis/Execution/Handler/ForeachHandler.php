<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\EvaluationData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\Loop\LoopIteration;
use PHPVerify\Analysis\Policy\VariablePolicy;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ArrayKeyType;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\NeverType;

/**
 * Executes `foreach ($array as $key => $value)` by value over arrays, through its invariant.
 *
 * PHP evaluates the array once and iterates over that copy in insertion order, whatever the body does to the
 * variable it came from. The copy and the number of entries already visited, the position, are kept in hidden
 * variables whose names no PHP code can write; invariants read the position as `\PHPVerify\position()`. At the head
 * the position is between 0 and the count; the loop leaves when it reaches the count, and terminates without a
 * declared measure because the count minus the position decreases. Each exit restores the hidden variables of an
 * enclosing foreach, so they never escape the statement.
 */
class ForeachHandler extends AbstractLoopHandler
{
    /** Hidden variable holding the iterated copy. */
    public const string ARRAY_VARIABLE = 'foreach.array';

    /** Hidden variable holding the number of entries visited at the head, read by `\PHPVerify\position()`. */
    public const string POSITION_VARIABLE = 'foreach.position';

    /**
     * @param VariablePolicy $variables Policy deciding which names are locals.
     */
    public function __construct(private readonly VariablePolicy $variables) {}

    /**
     * Accepts by-value foreach loops whose key and value targets are distinct local variables.
     *
     * @param Stmt $statement PHP statement node.
     * @return bool True for supported foreach loops.
     */
    public function supports(Stmt $statement): bool
    {
        $names = $statement instanceof Stmt\Foreach_ && !$statement->byRef
            ? array_map($this->localName(...), array_values(array_filter([$statement->keyVar, $statement->valueVar])))
            : [null];

        return !in_array(null, $names, true) && count(array_unique($names)) === count($names);
    }

    /**
     * Evaluates the array once, then abstracts the iterations by the invariant; an array known to be empty is not iterated.
     *
     * @inheritDoc
     */
    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        $exits = [];
        foreach ($context->evaluations(self::loop($statement)->expr, $state) as $evaluation) {
            $exits = [...$exits, ...$this->over($evaluation, $statement, $context)];
        }

        return $exits;
    }

    /**
     * Executes the loop over one evaluated array.
     *
     * @param EvaluationData $evaluation State before the first iteration and the array.
     * @param Stmt $statement Foreach loop.
     * @param ExecutionContextInterface $context Context for evaluation, nesting and obligations.
     * @return list<SymbolicStateData> States after the loop.
     * @throws UnsupportedException When the value is not an array, or the loop is unsupported.
     */
    private function over(EvaluationData $evaluation, Stmt $statement, ExecutionContextInterface $context): array
    {
        $array = $evaluation->value;
        $type = $array->sort instanceof ArrayType ? $array->sort : throw new UnsupportedException("Unsupported foreach over {$array->sort->name()}.");
        $before = $evaluation->state->withPath($context->obligations()->assumeSafe($evaluation->state->path, $array));
        if ($type->value instanceof NeverType) {
            return [$before];
        }

        $entry = $before
            ->withVariable(self::ARRAY_VARIABLE, $array->withoutSafety())
            ->withVariable(self::POSITION_VARIABLE, new ExpressionData(SortEnum::Int, SmtBuilder::integer(0)));
        $iteration = LoopIteration::begin($statement, $entry, $this->modified($statement, $context), $context, self::remaining(...));
        $exits = $iteration === null ? [] : $this->iterate($statement, $iteration, $context);

        return array_map(static fn (SymbolicStateData $exit): SymbolicStateData => self::restore($exit, $before), $exits);
    }

    /**
     * Declares the key and value variables, the variables the array expression and the body change.
     *
     * The hidden variables are restored on every exit, so they are not declared.
     *
     * @inheritDoc
     */
    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        $loop = self::loop($statement);

        return array_values(array_unique([...self::targets($loop), ...$context->modifiedBy([$loop->expr, ...$loop->stmts])]));
    }

    /** @inheritDoc */
    protected function iterate(Stmt $statement, LoopIteration $iteration, ExecutionContextInterface $context): array
    {
        $loop = self::loop($statement);
        $head = $iteration->head();
        $copy = $head->variables[self::ARRAY_VARIABLE];
        $position = $head->variables[self::POSITION_VARIABLE]->term;
        $count = PhpArraySmt::count($copy->term);
        $bounded = $head->assuming(SmtBuilder::and(SmtBuilder::apply('<=', '0', $position), SmtBuilder::apply('<=', $position, $count)));
        $type = $copy->sort instanceof ArrayType ? $copy->sort : throw new \LogicException('Expected an array copy.');

        $visiting = $bounded->assuming(SmtBuilder::apply('<', $position, $count))
            ->withVariable(self::name($loop->valueVar), new ExpressionData($type->value, PhpArraySmt::valueAt($copy->term, $position)));
        if ($loop->keyVar !== null) {
            $visiting = $visiting->withVariable(self::name($loop->keyVar), new ExpressionData(new ArrayKeyType(), PhpArraySmt::keyAt($copy->term, $position)));
        }

        $body = $this->body($loop->stmts, $visiting, $context);
        $next = new ExpressionData(SortEnum::Int, SmtBuilder::apply('+', $position, '1'));
        foreach ($body->continued as $state) {
            $iteration->back($state->withVariable(self::ARRAY_VARIABLE, $copy)->withVariable(self::POSITION_VARIABLE, $next));
        }

        return [$bounded->assuming(SmtBuilder::apply('=', $position, $count)), ...$body->broken];
    }

    /** @inheritDoc */
    protected function repeated(Stmt $statement): array
    {
        return self::loop($statement)->stmts;
    }

    /**
     * Adds the key and value variables and the position, which every iteration changes, to the body's declarations.
     *
     * @inheritDoc
     */
    protected function modified(Stmt $statement, ExecutionContextInterface $context): array
    {
        return array_values(array_unique([...parent::modified($statement, $context), ...self::targets(self::loop($statement)), self::POSITION_VARIABLE]));
    }

    /**
     * Builds the intrinsic termination measure: the entries not yet visited.
     *
     * @param SymbolicStateData $state State at a checkpoint of the loop.
     * @return ExpressionData Integer measure.
     */
    private static function remaining(SymbolicStateData $state): ExpressionData
    {
        return new ExpressionData(SortEnum::Int, SmtBuilder::apply(
            '-',
            PhpArraySmt::count($state->variables[self::ARRAY_VARIABLE]->term),
            $state->variables[self::POSITION_VARIABLE]->term,
        ));
    }

    /**
     * Gives a state leaving the loop the hidden variables it had before the loop, those of an enclosing foreach or none.
     *
     * @param SymbolicStateData $exit State leaving the loop.
     * @param SymbolicStateData $before State before the loop.
     * @return SymbolicStateData State without this loop's hidden variables.
     */
    private static function restore(SymbolicStateData $exit, SymbolicStateData $before): SymbolicStateData
    {
        foreach ([self::ARRAY_VARIABLE, self::POSITION_VARIABLE] as $name) {
            $value = $before->variables[$name] ?? null;
            $exit = $value === null ? $exit->withoutVariables([$name]) : $exit->withVariable($name, $value);
        }

        return $exit;
    }

    /**
     * Lists the names of the key and value variables.
     *
     * @param Stmt\Foreach_ $loop Foreach loop accepted by supports().
     * @return list<string> Variable names.
     */
    private static function targets(Stmt\Foreach_ $loop): array
    {
        return array_map(self::name(...), array_values(array_filter([$loop->keyVar, $loop->valueVar])));
    }

    /**
     * Returns the name of a target that is a statically named local variable.
     *
     * @param Expr $target Key or value target.
     * @return string|null Variable name, or null for other targets.
     */
    private function localName(Expr $target): ?string
    {
        $name = $target instanceof Expr\Variable && is_string($target->name) ? $target->name : null;

        return $name !== null && $this->variables->isLocal($name) ? $name : null;
    }

    /**
     * Returns the name of a target accepted by supports().
     *
     * @param Expr $target Key or value target.
     * @return string Variable name without the dollar sign.
     */
    private static function name(Expr $target): string
    {
        return $target instanceof Expr\Variable && is_string($target->name) ? $target->name : throw new \LogicException('Expected a variable.');
    }

    /**
     * Narrows a statement accepted by supports().
     *
     * @param Stmt $statement Statement accepted by supports().
     * @return Stmt\Foreach_ The foreach loop.
     */
    private static function loop(Stmt $statement): Stmt\Foreach_
    {
        return $statement instanceof Stmt\Foreach_ ? $statement : throw new \LogicException('Expected a foreach loop.');
    }
}
