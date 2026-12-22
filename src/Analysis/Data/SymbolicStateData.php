<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Immutable symbolic state of one execution path: its path condition and variable bindings.
 */
final readonly class SymbolicStateData
{
    /**
     * @param string $path SMT path condition under which this state is reached.
     * @param array<string, ExpressionData> $variables Symbolic value of each initialized variable.
     */
    public function __construct(
        public string $path,
        public array $variables,
    ) {}

    /**
     * Returns a copy reached under the given path condition.
     *
     * @param string $path Replacement SMT path condition.
     * @return self State with the same variables.
     */
    public function withPath(string $path): self
    {
        return new self($path, $this->variables);
    }

    /**
     * Returns a copy whose path additionally assumes the condition.
     *
     * @param string $condition Boolean SMT term.
     * @return self State with the strengthened path.
     */
    public function assuming(string $condition): self
    {
        return $this->withPath(SmtBuilder::and($this->path, $condition));
    }

    /**
     * Returns a copy in which the variable is bound to the given value.
     *
     * @param string $name Variable name without the dollar sign.
     * @param ExpressionData $value Symbolic value whose safety is already implied by the path.
     * @return self State with the updated binding.
     */
    public function withVariable(string $name, ExpressionData $value): self
    {
        return new self($this->path, [...$this->variables, $name => $value]);
    }

    /**
     * Returns a copy without the given variables.
     *
     * @param list<string> $names Variable names without the dollar sign.
     * @return self State without those bindings.
     */
    public function withoutVariables(array $names): self
    {
        return new self($this->path, array_diff_key($this->variables, array_flip($names)));
    }
}
