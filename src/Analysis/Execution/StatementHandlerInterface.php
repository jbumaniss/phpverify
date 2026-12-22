<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Symbolically executes one kind of PHP statement.
 */
interface StatementHandlerInterface
{
    /**
     * Tells whether this handler executes the given statement.
     *
     * @param Stmt $statement PHP statement node.
     * @return bool True when the handler handles the statement.
     */
    public function supports(Stmt $statement): bool;

    /**
     * Executes a supported statement on one state.
     *
     * @param Stmt $statement Statement accepted by supports().
     * @param SymbolicStateData $state State before the statement.
     * @param ExecutionContextInterface $context Services for evaluation, nesting and recording.
     * @return list<SymbolicStateData> States after the statement; empty when every path ends.
     * @throws UnsupportedException When the statement is outside the supported subset.
     */
    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array;
}
