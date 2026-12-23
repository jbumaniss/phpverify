<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Declares which variables a statement handler may change, so that loops containing its statements can be abstracted.
 *
 * A statement inside a loop whose handler does not implement this interface makes the loop unsupported.
 */
interface VariableEffectsInterface
{
    /**
     * Lists the variables that executing a statement may assign, remove or give another type on any path continuing after it, including through its nested statements and expressions.
     *
     * Nested statements and expressions are resolved through ExecutionContextInterface::modifiedBy(), so each handler declares only its own effects.
     *
     * @param Stmt $statement Statement accepted by the handler's supports().
     * @param ExecutionContextInterface $context Context resolving nested statements and expressions.
     * @return list<string> Variable names without the dollar sign; empty when no path continuing after the statement changes a variable.
     * @throws UnsupportedException When the effects cannot be established.
     */
    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array;
}
