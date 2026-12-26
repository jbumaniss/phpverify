<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\CompletionData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\Completion\CatchFrame;
use PHPVerify\Analysis\Execution\Completion\FinallyBarrier;
use PHPVerify\Analysis\Execution\Completion\FinallyFrame;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;
use PHPVerify\Analysis\Execution\VariableEffectsInterface;
use PHPVerify\Analysis\Policy\VariablePolicy;
use PHPVerify\Analysis\Type\ThrowableType;

/**
 * Executes try statements with catch clauses and a finally block.
 *
 * Only modelled exceptions reach a clause: a runtime error remains a safety obligation at the operation causing it,
 * whether or not PHP would let the statement catch it.
 */
class TryHandler implements StatementHandlerInterface, VariableEffectsInterface
{
    /**
     * @param VariablePolicy $variables Policy deciding which names are locals.
     */
    public function __construct(private readonly VariablePolicy $variables) {}

    /**
     * Accepts try statements.
     *
     * @param Stmt $statement PHP statement node.
     * @return bool True for try statements.
     */
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\TryCatch;
    }

    /**
     * Executes the block and the clauses of its exceptions, then the finally block on every path leaving them.
     *
     * @param Stmt $statement Try statement.
     * @param SymbolicStateData $state State before the statement.
     * @param ExecutionContextInterface $context Context for nested statements and completions.
     * @return list<SymbolicStateData> States leaving the statement normally.
     * @throws UnsupportedException When a clause names a class whose matching is not established.
     */
    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        $statement = $statement instanceof Stmt\TryCatch ? $statement : throw new \LogicException('Expected a try statement.');

        if ($statement->finally === null) {
            return $this->catching($statement, $state, $context);
        }

        $frame = new FinallyFrame();
        $states = $context->completions()->within($frame, fn (): array => $this->catching($statement, $state, $context));
        $states = $this->finally($statement->finally, $states, $context);
        foreach ($frame->pending() as $completion) {
            foreach ($this->finally($statement->finally, [$completion->state], $context) as $after) {
                $context->completions()->complete($completion->withState($after));
            }
        }

        return $states;
    }

    /**
     * Executes the finally block. A return or exception inside it leaves for the enclosing constructs, so the
     * completion waiting for the block is resumed only from the states returned here.
     *
     * @param Stmt\Finally_ $block Finally block.
     * @param list<SymbolicStateData> $states States entering it.
     * @param ExecutionContextInterface $context Context for nested statements and completions.
     * @return list<SymbolicStateData> States reaching its end.
     */
    private function finally(Stmt\Finally_ $block, array $states, ExecutionContextInterface $context): array
    {
        return $context->completions()->within(new FinallyBarrier(), static fn (): array => $context->walk($block->stmts, $states));
    }

    /**
     * Declares the variables the block, a clause or the finally block may change, and the variables holding caught exceptions.
     *
     * @param Stmt $statement Statement accepted by supports().
     * @param ExecutionContextInterface $context Context resolving nested effects.
     * @return list<string> Changed variable names.
     */
    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        if (!$statement instanceof Stmt\TryCatch) {
            return [];
        }

        $variables = array_filter(array_map($this->variable(...), $statement->catches), is_string(...));
        $nested = array_merge($statement->stmts, ...array_map(static fn (Stmt\Catch_ $clause): array => $clause->stmts, $statement->catches));

        return array_values(array_unique([...$variables, ...$context->modifiedBy([...$nested, ...($statement->finally?->stmts ?? [])])]));
    }

    /**
     * Executes the block and the clauses. A clause runs outside the block, so what it throws reaches no sibling.
     *
     * @param Stmt\TryCatch $statement Try statement.
     * @param SymbolicStateData $state State before the statement.
     * @param ExecutionContextInterface $context Context for nested statements and completions.
     * @return list<SymbolicStateData> States leaving the block or a clause normally.
     */
    private function catching(Stmt\TryCatch $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        $clauses = $this->clauses($statement, $context);
        $frame = new CatchFrame();
        $states = $context->completions()->within($frame, static fn (): array => $context->walk($statement->stmts, [$state]));
        foreach ($frame->throws() as $thrown) {
            $states = [...$states, ...$this->dispatch($clauses, $thrown, $context)];
        }

        return $states;
    }

    /**
     * Lists the classes the clauses match, in the order PHP tries them.
     *
     * Every name is resolved before the block runs, so a class of unknown ancestry is never taken for one that
     * does not match. An empty body becomes an empty statement, so every caught path spends a step.
     *
     * @param Stmt\TryCatch $statement Try statement.
     * @param ExecutionContextInterface $context Context knowing the exception classes.
     * @return list<array{string, string|null, list<Stmt>}> Class, variable receiving the exception, and clause body.
     * @throws UnsupportedException When a class is not a supported exception or a variable is not a local.
     */
    private function clauses(Stmt\TryCatch $statement, ExecutionContextInterface $context): array
    {
        $clauses = [];
        foreach ($statement->catches as $clause) {
            $variable = $this->variable($clause);
            foreach ($clause->types as $type) {
                $clauses[] = [$context->throwables()->matchable($type), $variable, $clause->stmts ?: [new Stmt\Nop()]];
            }
        }

        return $clauses;
    }

    /**
     * Executes the first clause matching an exception. Where its class is only partly known, each clause that may
     * match runs with what matching it implies, and later clauses see what not matching it implies; what no clause
     * certainly catches continues outwards.
     *
     * @param list<array{string, string|null, list<Stmt>}> $clauses Clauses in order.
     * @param CompletionData $thrown Exception thrown in the block.
     * @param ExecutionContextInterface $context Context for clause bodies and completions.
     * @return list<SymbolicStateData> States leaving a clause normally.
     */
    private function dispatch(array $clauses, CompletionData $thrown, ExecutionContextInterface $context): array
    {
        $states = [];
        $remaining = $thrown->exception();
        foreach ($clauses as [$class, $variable, $body]) {
            $caught = $remaining?->matching($class);
            if ($caught !== null) {
                $entry = $variable === null ? $thrown->state : $thrown->state->withVariable($variable, $caught->value());
                $states = [...$states, ...$context->walk($body, [$entry])];
                $remaining = $remaining?->without($class);
            }
        }
        if ($remaining instanceof ThrowableType) {
            $context->completions()->complete(CompletionData::throw($thrown->state, $remaining));
        }

        return $states;
    }

    /**
     * Returns the variable receiving the exception of a clause.
     *
     * @param Stmt\Catch_ $clause Catch clause.
     * @return string|null Variable name without the dollar sign; null when the clause names none.
     * @throws UnsupportedException When it is not a local variable.
     */
    private function variable(Stmt\Catch_ $clause): ?string
    {
        $name = $clause->var?->name;

        return $name === null || (is_string($name) && $this->variables->isLocal($name))
            ? $name
            : throw new UnsupportedException('Unsupported catch: the exception can only be assigned to a local variable.');
    }
}
