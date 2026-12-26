<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Completion;

use PHPVerify\Analysis\Data\CompletionData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Execution\SymbolicSizeBudget;

/**
 * Enclosing constructs of the statement being executed, innermost last: the single route of every abrupt completion.
 */
final class CompletionStack
{
    /** @var list<CompletionFrameInterface> */
    private array $frames = [];

    /**
     * @param CompletionFrameInterface $function Outermost frame, receiving what leaves the function body.
     * @param SymbolicSizeBudget $size Budget charged for the path of every completion, which its receiver keeps.
     */
    public function __construct(
        private readonly CompletionFrameInterface $function,
        private readonly SymbolicSizeBudget $size = new SymbolicSizeBudget(),
    ) {}

    /**
     * Executes statements inside a construct.
     *
     * @param CompletionFrameInterface $frame Construct receiving their abrupt completions.
     * @param \Closure(): list<SymbolicStateData> $walk Executes the statements.
     * @return list<SymbolicStateData> States completing normally.
     */
    public function within(CompletionFrameInterface $frame, \Closure $walk): array
    {
        $this->frames[] = $frame;
        try {
            return $walk();
        } finally {
            array_pop($this->frames);
        }
    }

    /**
     * Sends an abrupt completion outwards until a construct intercepts it.
     *
     * @param CompletionData $completion Completion of the current statement.
     */
    public function complete(CompletionData $completion): void
    {
        $this->size->reserve($completion->state->path);
        foreach (array_reverse($this->frames) as $frame) {
            $completion = $frame->receive($completion);
            if ($completion === null) {
                return;
            }
        }

        $this->function->receive($completion);
    }

    /**
     * Counts the loops and switches a break or continue of the current statement may leave: those inside the innermost finally block.
     *
     * @return int Number of enclosing loops and switches.
     */
    public function jumpTargets(): int
    {
        $targets = 0;
        foreach (array_reverse($this->frames) as $frame) {
            if ($frame instanceof FinallyBarrier) {
                break;
            }
            $targets += $frame instanceof JumpTargetInterface ? 1 : 0;
        }

        return $targets;
    }
}
