<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Loop;

use PHPVerify\Analysis\Data\CompletionData;
use PHPVerify\Analysis\Data\LoopBodyData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\JumpEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\Completion\CompletionStack;
use PHPVerify\Analysis\Execution\Completion\FunctionFrame;
use PHPVerify\Analysis\Execution\Completion\LoopFrame;
use PHPVerify\Analysis\Loop\LoopContractResolverInterface;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;

/**
 * Loop services of one function body: loop contracts, the integer domain of iteration constants, and the enclosing loop bodies receiving break and continue.
 */
final class LoopContext
{
    private readonly CompletionStack $completions;

    /**
     * @param IntegerSemanticsInterface $integers Program integer semantics constraining iteration constants.
     * @param LoopContractResolverInterface|null $contracts Loop contracts; null makes loops unsupported.
     * @param CompletionStack|null $completions Completion stack of the body; null keeps a separate one for the loops alone.
     */
    public function __construct(
        private readonly IntegerSemanticsInterface $integers,
        private readonly ?LoopContractResolverInterface $contracts = null,
        ?CompletionStack $completions = null,
    ) {
        $this->completions = $completions ?? new CompletionStack(new FunctionFrame());
    }

    /**
     * Returns the loop contracts of the body.
     *
     * @return LoopContractResolverInterface Invariants, measures and iteration constants.
     * @throws UnsupportedException When no loop contracts are available.
     */
    public function contracts(): LoopContractResolverInterface
    {
        return $this->contracts ?? throw new UnsupportedException('Unsupported loop: no loop contracts are available.');
    }

    /**
     * Returns the program integer semantics.
     *
     * @return IntegerSemanticsInterface Semantics defining the domain of iteration constants.
     */
    public function integers(): IntegerSemanticsInterface
    {
        return $this->integers;
    }

    /**
     * Executes one loop body as the innermost enclosing loop, collecting the states its jumps leave.
     *
     * @param \Closure(): list<SymbolicStateData> $walk Executes the body and returns the states reaching its end.
     * @return LoopBodyData States continuing with the next iteration and states leaving the loop by break.
     */
    public function body(\Closure $walk): LoopBodyData
    {
        $loop = new LoopFrame();
        $ends = $this->completions->within($loop, $walk);

        return new LoopBodyData([...$ends, ...$loop->continues()], $loop->breaks());
    }

    /**
     * Sends a state to the loop or switch a break or continue statement ends at.
     *
     * @param JumpEnum $jump Kind of jump.
     * @param int $levels Number of enclosing loops and switches the jump leaves, at least one.
     * @param SymbolicStateData $state State at the jump.
     * @throws UnsupportedException When fewer of them enclose the jump.
     */
    public function jump(JumpEnum $jump, int $levels, SymbolicStateData $state): void
    {
        $targets = $this->completions->jumpTargets();
        if ($levels < 1 || $levels > $targets) {
            $name = strtolower($jump->name);
            throw new UnsupportedException("Unsupported {$name} {$levels}: only {$targets} enclosing loops or switches.");
        }

        $this->completions->complete(CompletionData::jump($jump, $levels, $state));
    }
}
