<?php

declare(strict_types=1);

namespace PHPVerify;

/**
 * Result of verifying one annotated declaration.
 */
final readonly class VerificationResult
{
    /**
     * @param string $name Qualified name of a function, or name of a method.
     * @param int $line Line the declaration starts at.
     * @param VerificationStatus $status Outcome.
     * @param string $message Human-readable explanation.
     * @param string|null $counterexample Solver model, when available.
     * @param string|null $class Qualified name of the class declaring a method; null for functions and anonymous classes.
     * @param int|null $causeLine Line of the statement that is not supported, when one is known.
     */
    public function __construct(
        public string $name,
        public int $line,
        public VerificationStatus $status,
        public string $message,
        public ?string $counterexample = null,
        public ?string $class = null,
        public ?int $causeLine = null,
    ) {}

    /**
     * Returns the result naming the class that declares the method.
     *
     * @param string|null $class Qualified class name, or null when there is none.
     * @return self Same result with the class.
     */
    public function inClass(?string $class): self
    {
        return new self($this->name, $this->line, $this->status, $this->message, $this->counterexample, $class, $this->causeLine);
    }

    /**
     * Returns the full name of the declaration.
     *
     * @return string Function name, or `Class::method`.
     */
    public function declaration(): string
    {
        return $this->class === null ? $this->name : $this->class . '::' . $this->name;
    }
}
