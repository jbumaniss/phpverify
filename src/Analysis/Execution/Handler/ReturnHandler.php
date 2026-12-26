<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\CompletionData;
use PHPVerify\Analysis\Data\EvaluationData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;
use PHPVerify\Analysis\Execution\VariableEffectsInterface;
use PHPVerify\Analysis\Type\NullType;
use PHPVerify\Analysis\Type\VoidType;

/**
 * Executes return statements, with a value or, in void functions and constructors, without one.
 */
class ReturnHandler implements StatementHandlerInterface, VariableEffectsInterface
{
    /**
     * Accepts return statements.
     *
     * @param Stmt $statement PHP statement node.
     * @return bool True for returns.
     */
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Return_;
    }

    /**
     * Completes the current path with the returned value, which is fixed here whatever runs before the function ends.
     *
     * @param Stmt $statement Return statement.
     * @param SymbolicStateData $state State before the return.
     * @param ExecutionContextInterface $context Context receiving the completion.
     * @return list<SymbolicStateData> Always empty.
     * @throws UnsupportedException When the value does not have the declared type, or is missing.
     */
    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        $expression = $statement instanceof Stmt\Return_ ? $statement->expr : null;
        $evaluation = $expression === null ? $this->withoutValue($state, $context) : $context->evaluateWithEffects($expression, $state);
        if ($evaluation !== null) {
            $value = $expression === null ? $evaluation->value : $evaluation->value->convertTo($context->returnSort());
            $path = $context->obligations()->assumeSafe($evaluation->state->path, $value);
            $context->completions()->complete(CompletionData::return($evaluation->state->withPath($path), $value->withoutSafety()));
        }

        return [];
    }

    /**
     * Evaluates `return;`, which PHP allows in void functions and constructors.
     *
     * @param SymbolicStateData $state State before the return.
     * @param ExecutionContextInterface $context Context knowing the return type.
     * @return EvaluationData Unchanged state and the result of such a function.
     * @throws UnsupportedException In a function returning a value.
     */
    private function withoutValue(SymbolicStateData $state, ExecutionContextInterface $context): EvaluationData
    {
        return new EvaluationData($state, match (true) {
            $context->returnSort() instanceof VoidType => VoidType::value(),
            $context->returnSort() instanceof NullType => NullType::value(),
            default => throw new UnsupportedException("Unsupported return without a value in a function returning {$context->returnSort()->name()}."),
        });
    }

    /**
     * Declares the variables the returned expression changes, which an enclosing construct may observe when it
     * replaces the return.
     *
     * @param Stmt $statement Statement accepted by supports().
     * @param ExecutionContextInterface $context Context resolving expression effects.
     * @return list<string> Changed variable names.
     */
    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        return $statement instanceof Stmt\Return_ && $statement->expr !== null ? $context->modifiedBy([$statement->expr]) : [];
    }
}
