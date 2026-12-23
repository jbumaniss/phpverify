<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;
use PHPVerify\Analysis\Execution\VariableEffectsInterface;
use PHPVerify\Analysis\Policy\VariablePolicy;
use PHPVerify\Analysis\Type\NullType;
use PHPVerify\Analysis\Type\OffsetWritableInterface;

/**
 * Executes `unset()` of local variables, after which they are definitely uninitialized, and of their elements.
 */
class UnsetHandler implements StatementHandlerInterface, VariableEffectsInterface
{
    /**
     * @param VariablePolicy $variables Policy deciding which names are locals.
     */
    public function __construct(private readonly VariablePolicy $variables) {}

    /**
     * Accepts `unset()` whose every target is a statically named local variable or a direct element of one.
     *
     * @param Stmt $statement PHP statement node.
     * @return bool True for unset statements of locals and their elements only.
     */
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Unset_ && count($this->targets($statement)) === count($statement->vars);
    }

    /**
     * Removes the targets in order; unsetting a variable or element that does not exist has no effect in PHP.
     *
     * @param Stmt $statement Statement accepted by supports().
     * @param SymbolicStateData $state State before the statement.
     * @param ExecutionContextInterface $context Context evaluating offsets and collecting their safety obligations.
     * @return list<SymbolicStateData> State after the removals; empty when an offset reads an undefined variable.
     * @throws UnsupportedException For a container without offset removal.
     */
    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        foreach ($statement instanceof Stmt\Unset_ ? $statement->vars : [] as $target) {
            $state = $target instanceof Expr\ArrayDimFetch ? $this->removeElement($target, $state, $context) : $state->withoutVariables($this->targets(new Stmt\Unset_([$target])));
            if ($state === null) {
                return [];
            }
        }

        return [$state];
    }

    /**
     * Declares the removed variables and the variables whose elements are removed.
     *
     * @param Stmt $statement Statement accepted by supports().
     * @param ExecutionContextInterface $context Unused context.
     * @return list<string> Variable names.
     */
    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        return array_values(array_unique($this->targets($statement)));
    }

    /**
     * Removes an element of a local variable.
     *
     * A variable without a binding, uninitialized or potentially initialized, keeps its state: where it exists,
     * nothing is known about its elements anyway.
     *
     * @param Expr\ArrayDimFetch $target Element target with an offset.
     * @param SymbolicStateData $state State before the removal.
     * @param ExecutionContextInterface $context Context evaluating the offset.
     * @return SymbolicStateData|null State after the removal; null when the offset reads an undefined variable.
     * @throws UnsupportedException For a container without offset removal.
     */
    private function removeElement(Expr\ArrayDimFetch $target, SymbolicStateData $state, ExecutionContextInterface $context): ?SymbolicStateData
    {
        $name = $this->targets(new Stmt\Unset_([$target]))[0];
        $container = $state->variables[$name] ?? null;
        $offset = $target->dim === null ? null : $context->evaluate($target->dim, $state);
        $type = $container?->sort;
        if ($container === null || $type instanceof NullType || $offset === null) {
            return $offset === null && $target->dim !== null ? null : $state;
        }

        $removed = $type instanceof OffsetWritableInterface
            ? $type->unsetOffset($container, $offset)
            : throw new UnsupportedException("Unsupported unset of an offset of {$type->name()}.");

        return $state
            ->withPath($context->obligations()->assumeSafe($state->path, $removed))
            ->withVariable($name, $removed->withoutSafety());
    }

    /**
     * Lists the local variables among the statement's targets, directly or as the containers of their elements.
     *
     * @param Stmt $statement Statement to inspect.
     * @return list<string> Variable names without the dollar sign, one per supported target.
     */
    private function targets(Stmt $statement): array
    {
        $names = [];
        foreach ($statement instanceof Stmt\Unset_ ? $statement->vars : [] as $target) {
            $variable = $target instanceof Expr\ArrayDimFetch && $target->dim !== null ? $target->var : $target;
            $name = $variable instanceof Expr\Variable ? $variable->name : null;
            if (is_string($name) && $this->variables->isLocal($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }
}
