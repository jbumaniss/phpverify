<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Handler;

use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\JumpEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;
use PHPVerify\Analysis\Execution\VariableEffectsInterface;

/**
 * Executes break and continue, sending the state to the enclosing loop or switch they end at.
 */
class JumpHandler implements StatementHandlerInterface, VariableEffectsInterface
{
    /**
     * Accepts break and continue statements.
     *
     * @param Stmt $statement PHP statement node.
     * @return bool True for break and continue.
     */
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Break_ || $statement instanceof Stmt\Continue_;
    }

    /**
     * Ends the path here and hands its state to the loop the statement leaves.
     *
     * @param Stmt $statement Break or continue statement.
     * @param SymbolicStateData $state State at the statement.
     * @param ExecutionContextInterface $context Context holding the enclosing loops.
     * @return list<SymbolicStateData> Always empty.
     * @throws UnsupportedException For a level that is not a positive integer literal or exceeds the enclosing loops.
     */
    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        $jump = $statement instanceof Stmt\Break_ ? JumpEnum::Break : JumpEnum::Continue;
        $context->loops()->jump($jump, $this->levels($statement->num ?? null, $jump), $state);

        return [];
    }

    /**
     * Returns the number of loops a jump leaves.
     *
     * @param Expr|null $level Written level, or null for one.
     * @param JumpEnum $jump Kind of jump.
     * @return int Positive number of loops.
     * @throws UnsupportedException When the level is not a positive integer literal.
     */
    private function levels(?Expr $level, JumpEnum $jump): int
    {
        return match (true) {
            $level === null => 1,
            $level instanceof Scalar\Int_ && $level->value >= 1 => $level->value,
            default => throw new UnsupportedException('Unsupported ' . strtolower($jump->name) . ' level: it must be a positive integer literal.'),
        };
    }

    /**
     * Declares that break and continue pass the state unchanged to the loop they leave.
     *
     * @param Stmt $statement Statement accepted by supports().
     * @param ExecutionContextInterface $context Unused context.
     * @return list<string> Always empty.
     */
    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        return [];
    }
}
