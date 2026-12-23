<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Compiler\Rule\CallResultRule;
use PHPVerify\Analysis\Compiler\Rule\UpdateValueRule;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;
use PHPVerify\Analysis\Execution\VariableEffectsInterface;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Type\UndeclaredVariableTypes;
use PHPVerify\Analysis\Type\VariableTypesInterface;

/**
 * Executes assignment, compound assignment, increment and decrement statements, and call statements.
 *
 * A statement's doc comment may declare the types of the variables it assigns, as `@var list<int> $items` before
 * `$items = [];`: the assigned value is converted to the declared type, so a variable can start as the empty array
 * and receive elements in a loop. A value the declared type does not accept gives unknown.
 */
class AssignmentHandler implements StatementHandlerInterface, VariableEffectsInterface
{
    /**
     * @param VariableTypesInterface $types Source of declared variable types.
     */
    public function __construct(private readonly VariableTypesInterface $types = new UndeclaredVariableTypes()) {}

    /**
     * Accepts update and call statements, leaving other expression statements to later handlers.
     *
     * @param Stmt $statement PHP statement node.
     * @return bool True for expression statements whose expression updates a variable or calls a function or static method.
     */
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Expression
            && (UpdateValueRule::isUpdate($statement->expr) || CallResultRule::isCall($statement->expr));
    }

    /**
     * Applies the statement's effects on the current path and requires its value to be safe, discarding the value.
     *
     * @param Stmt $statement Statement accepted by supports().
     * @param SymbolicStateData $state State before the statement.
     * @param ExecutionContextInterface $context Context for evaluation and obligations.
     * @return list<SymbolicStateData> Updated state; empty when the path reads an undefined variable.
     * @throws UnsupportedException For an unsupported update, target, call or declared type.
     */
    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        $evaluation = $statement instanceof Stmt\Expression ? $context->evaluateWithEffects($statement->expr, $state) : null;
        if ($evaluation === null) {
            return [];
        }

        $updated = $evaluation->state->withPath($context->obligations()->assumeSafe($evaluation->state->path, $evaluation->value));
        foreach ($this->types->variableTypes($statement->getDocComment()?->getText()) as $name => $type) {
            $value = $updated->variables[$name] ?? null;
            $updated = $value === null ? $updated : $updated->withVariable($name, self::declared($name, $value, $type));
        }

        return [$updated];
    }

    /**
     * Converts a variable's value to its declared type.
     *
     * @param string $name Variable name.
     * @param ExpressionData $value Value after the statement.
     * @param TypeInterface $type Declared type.
     * @return ExpressionData Value of the declared type.
     * @throws UnsupportedException When the declared type does not accept the value.
     */
    private static function declared(string $name, ExpressionData $value, TypeInterface $type): ExpressionData
    {
        return $value->convertsTo($type)
            ? $value->convertTo($type)
            : throw new UnsupportedException("\${$name} of type {$value->sort->name()} does not have the declared type {$type->name()}.");
    }

    /**
     * Declares the variables the statement's expression updates.
     *
     * @param Stmt $statement Statement accepted by supports().
     * @param ExecutionContextInterface $context Context resolving expression effects.
     * @return list<string> Updated variable names.
     */
    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        return $statement instanceof Stmt\Expression ? $context->modifiedBy([$statement->expr]) : [];
    }
}
