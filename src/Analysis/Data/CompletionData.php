<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PHPVerify\Analysis\Enum\CompletionEnum;
use PHPVerify\Analysis\Enum\JumpEnum;
use PHPVerify\Analysis\Type\ThrowableType;

/**
 * One abrupt completion of a statement: how control leaves it, the state there and the value it carries.
 */
final readonly class CompletionData
{
    /**
     * @param CompletionEnum $kind How control leaves the statement.
     * @param SymbolicStateData $state State at the completion; its path includes the safety of the carried value.
     * @param ExpressionData|null $value Returned value or thrown exception; null for break and continue.
     * @param int $levels Number of enclosing loops a break or continue still leaves; zero for the others.
     */
    private function __construct(
        public CompletionEnum $kind,
        public SymbolicStateData $state,
        public ?ExpressionData $value = null,
        public int $levels = 0,
    ) {}

    /**
     * Creates the completion of a return statement.
     *
     * @param SymbolicStateData $state State after evaluating the returned value.
     * @param ExpressionData $value Returned value; the void value when the function returns none.
     * @return self Return completion.
     */
    public static function return(SymbolicStateData $state, ExpressionData $value): self
    {
        return new self(CompletionEnum::Return, $state, $value);
    }

    /**
     * Creates the completion of a statement that throws.
     *
     * @param SymbolicStateData $state State after everything PHP evaluated before the exception was thrown.
     * @param ThrowableType $exception What is known of the exception's class.
     * @return self Exceptional completion.
     */
    public static function throw(SymbolicStateData $state, ThrowableType $exception): self
    {
        return new self(CompletionEnum::Throw, $state, $exception->value());
    }

    /**
     * Returns what is known of the thrown exception.
     *
     * @return ThrowableType|null Exception of a throw; null for other completions.
     */
    public function exception(): ?ThrowableType
    {
        return $this->kind === CompletionEnum::Throw && $this->value?->sort instanceof ThrowableType ? $this->value->sort : null;
    }

    /**
     * Creates the completion of a break or continue statement.
     *
     * @param JumpEnum $jump Kind of jump.
     * @param int $levels Number of enclosing loops it leaves, at least one.
     * @param SymbolicStateData $state State at the statement.
     * @return self Jump completion.
     */
    public static function jump(JumpEnum $jump, int $levels, SymbolicStateData $state): self
    {
        return new self($jump === JumpEnum::Break ? CompletionEnum::Break : CompletionEnum::Continue, $state, null, $levels);
    }

    /**
     * Tells whether the completion leaves enclosing loops.
     *
     * @return bool True for break and continue.
     */
    public function isJump(): bool
    {
        return $this->kind === CompletionEnum::Break || $this->kind === CompletionEnum::Continue;
    }

    /**
     * Returns the same completion leaving from a later state; the value it carries was fixed before.
     *
     * @param SymbolicStateData $state State the completion now leaves from.
     * @return self Completion of the same kind, value and levels.
     */
    public function withState(SymbolicStateData $state): self
    {
        return new self($this->kind, $state, $this->value, $this->levels);
    }

    /**
     * Returns the jump after leaving one enclosing loop.
     *
     * @return self Jump with one level less.
     */
    public function outward(): self
    {
        return new self($this->kind, $this->state, $this->value, $this->levels - 1);
    }
}
