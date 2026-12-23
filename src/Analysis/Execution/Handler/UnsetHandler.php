<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\InitializationEnum;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;
use PHPVerify\Analysis\Execution\VariableEffectsInterface;
use PHPVerify\Analysis\Policy\VariablePolicy;
use PHPVerify\Analysis\Smt\SmtBuilder;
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
     * Removes the targets in order; unsetting a variable, or a missing element of an array or null, has no effect in PHP.
     *
     * @param Stmt $statement Statement accepted by supports().
     * @param SymbolicStateData $state State before the statement.
     * @param ExecutionContextInterface $context Context evaluating offsets and collecting their safety obligations.
     * @return list<SymbolicStateData> State after the removals; empty when an undefined variable is read.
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
     * PHP evaluates the offset first, so its safety is required whatever the container. Removing from null has no
     * effect; an uninitialized variable makes PHP warn, as a read does; a potentially initialized variable may hold
     * a value whose offsets cannot be unset, which gives unknown.
     *
     * @param Expr\ArrayDimFetch $target Element target with an offset.
     * @param SymbolicStateData $state State before the removal.
     * @param ExecutionContextInterface $context Context evaluating the offset and collecting obligations.
     * @return SymbolicStateData|null State after the removal; null when an undefined variable is read.
     * @throws UnsupportedException For a potentially initialized variable or a container without offset removal.
     */
    private function removeElement(Expr\ArrayDimFetch $target, SymbolicStateData $state, ExecutionContextInterface $context): ?SymbolicStateData
    {
        $name = $this->targets(new Stmt\Unset_([$target]))[0];
        $offset = $target->dim === null ? null : $context->evaluate($target->dim, $state);
        if ($offset === null) {
            return null;
        }

        $container = $state->variables[$name] ?? null;
        $evaluated = $state->withPath($context->obligations()->assumeSafe($state->path, $offset));

        return match (true) {
            $container === null => $this->withoutElementOfUnbound($name, $evaluated, $context),
            $container->sort instanceof NullType => $evaluated,
            default => $this->withoutElement($name, $container, $offset->withoutSafety(), $evaluated, $context),
        };
    }

    /**
     * Handles a variable without a binding, which PHP reads as an undefined variable where it is uninitialized.
     *
     * @param string $name Variable name.
     * @param SymbolicStateData $state State after evaluating the offset.
     * @param ExecutionContextInterface $context Context collecting the initialization obligation.
     * @return null The path ends where the variable is read undefined.
     * @throws UnsupportedException For a potentially initialized variable.
     */
    private function withoutElementOfUnbound(string $name, SymbolicStateData $state, ExecutionContextInterface $context): null
    {
        if ($state->initialization($name) !== InitializationEnum::Uninitialized) {
            throw UnsupportedException::potentiallyInitialized($name);
        }

        $context->obligations()->assumeEstablished(ObligationEnum::VariableInitialization, $state->path, SmtBuilder::false());

        return null;
    }

    /**
     * Removes an element of a bound container through its type's offset semantics.
     *
     * @param string $name Variable name.
     * @param ExpressionData $container Container value.
     * @param ExpressionData $offset Offset value whose safety the state already assumes.
     * @param SymbolicStateData $state State after evaluating the offset.
     * @param ExecutionContextInterface $context Context collecting the removal's safety obligation.
     * @return SymbolicStateData State after the removal.
     * @throws UnsupportedException For a container without offset removal.
     */
    private function withoutElement(string $name, ExpressionData $container, ExpressionData $offset, SymbolicStateData $state, ExecutionContextInterface $context): SymbolicStateData
    {
        $type = $container->sort;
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
