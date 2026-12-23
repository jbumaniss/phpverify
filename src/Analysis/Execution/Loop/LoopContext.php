<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Loop;

use PHPVerify\Analysis\Data\LoopBodyData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\JumpEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Loop\LoopContractResolverInterface;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;

/**
 * Loop services of one function body: loop contracts, the integer domain of iteration constants, and the enclosing loop bodies receiving break and continue.
 */
final class LoopContext
{
    /** @var list<array{breaks: list<SymbolicStateData>, continues: list<SymbolicStateData>}> */
    private array $frames = [];

    /**
     * @param IntegerSemanticsInterface $integers Program integer semantics constraining iteration constants.
     * @param LoopContractResolverInterface|null $contracts Loop contracts; null makes loops unsupported.
     */
    public function __construct(
        private readonly IntegerSemanticsInterface $integers,
        private readonly ?LoopContractResolverInterface $contracts = null,
    ) {}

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
        $this->frames[] = ['breaks' => [], 'continues' => []];
        try {
            $ends = $walk();
        } finally {
            $frame = array_pop($this->frames);
        }

        return new LoopBodyData([...$ends, ...$frame['continues']], $frame['breaks']);
    }

    /**
     * Sends a state to the loop a break or continue statement leaves.
     *
     * @param JumpEnum $jump Kind of jump.
     * @param int $levels Number of enclosing loops the jump leaves, at least one.
     * @param SymbolicStateData $state State at the jump.
     * @throws UnsupportedException When fewer loops enclose the jump.
     */
    public function jump(JumpEnum $jump, int $levels, SymbolicStateData $state): void
    {
        $index = count($this->frames) - $levels;
        if ($levels < 1 || $index < 0) {
            $name = strtolower($jump->name);
            throw new UnsupportedException("Unsupported {$name} {$levels}: only " . count($this->frames) . ' enclosing loop' . (count($this->frames) === 1 ? '.' : 's.'));
        }

        $this->frames[$index][$jump === JumpEnum::Break ? 'breaks' : 'continues'][] = $state;
    }
}
