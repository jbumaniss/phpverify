<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PHPVerify\Analysis\Enum\InitializationEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Immutable symbolic state of one execution path: its path condition, variable bindings, what it establishes about variables without a binding, and its object state.
 *
 * A variable with a binding is definitely initialized. A variable without one is definitely uninitialized only when
 * the state establishes it, explicitly or through the state of unlisted variables; otherwise it is potentially
 * initialized. A missing binding alone is never proof that a variable does not exist.
 */
final readonly class SymbolicStateData
{
    /**
     * @param string $path SMT path condition under which this state is reached.
     * @param array<string, ExpressionData> $variables Symbolic value of each definitely initialized variable.
     * @param array<string, InitializationEnum> $initialization State of variables without a binding that differ from $unlisted.
     * @param InitializationEnum $unlisted State of every other variable without a binding; potentially initialized unless the creator establishes otherwise.
     * @param HeapData|null $heap State of every object on this path; null where no object state is modelled.
     */
    public function __construct(
        public string $path,
        public array $variables,
        public array $initialization = [],
        public InitializationEnum $unlisted = InitializationEnum::Potential,
        public ?HeapData $heap = null,
    ) {}

    /**
     * Returns the entry state of a function body, in which only its parameters exist.
     *
     * @param array<string, ExpressionData> $parameters Symbolic value of each parameter.
     * @param HeapData|null $heap Object state at entry; null where no object state is modelled.
     * @return self State in which every other variable is definitely uninitialized.
     */
    public static function entry(array $parameters, ?HeapData $heap = null): self
    {
        return new self(SmtBuilder::true(), $parameters, [], InitializationEnum::Uninitialized, $heap);
    }

    /**
     * Tells what the state establishes about a variable's existence.
     *
     * @param string $name Variable name without the dollar sign.
     * @return InitializationEnum Initialized when bound; otherwise the recorded or unlisted state.
     */
    public function initialization(string $name): InitializationEnum
    {
        return isset($this->variables[$name])
            ? InitializationEnum::Initialized
            : $this->initialization[$name] ?? $this->unlisted;
    }

    /**
     * Lists the variables whose state differs from the unlisted state: bound variables and recorded unbound ones.
     *
     * @return list<string> Variable names without the dollar sign.
     */
    public function listed(): array
    {
        return array_keys([...$this->initialization, ...$this->variables]);
    }

    /**
     * Returns a copy reached under the given path condition.
     *
     * @param string $path Replacement SMT path condition.
     * @return self State with the same variables.
     */
    public function withPath(string $path): self
    {
        return new self($path, $this->variables, $this->initialization, $this->unlisted, $this->heap);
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
     * Returns a copy with another object state.
     *
     * @param HeapData $heap Object state replacing the current one.
     * @return self State with the new heap.
     */
    public function withHeap(HeapData $heap): self
    {
        return new self($this->path, $this->variables, $this->initialization, $this->unlisted, $heap);
    }

    /**
     * Returns a copy in which the variable is bound to the given value, and therefore definitely initialized.
     *
     * @param string $name Variable name without the dollar sign.
     * @param ExpressionData $value Symbolic value whose safety is already implied by the path.
     * @return self State with the updated binding.
     */
    public function withVariable(string $name, ExpressionData $value): self
    {
        return new self($this->path, [...$this->variables, $name => $value], $this->initialization, $this->unlisted, $this->heap);
    }

    /**
     * Returns a copy in which the given variables are definitely uninitialized, as after `unset()`.
     *
     * @param list<string> $names Variable names without the dollar sign.
     * @return self State without those bindings.
     */
    public function withoutVariables(array $names): self
    {
        return $this->withUnbound($names, InitializationEnum::Uninitialized);
    }

    /**
     * Returns a copy in which the given variables are potentially initialized, holding no value the analysis can read.
     *
     * @param list<string> $names Variable names without the dollar sign.
     * @return self State without those bindings.
     */
    public function withPotential(array $names): self
    {
        return $this->withUnbound($names, InitializationEnum::Potential);
    }

    /**
     * Returns a copy in which the given variables have no binding and the given state.
     *
     * @param list<string> $names Variable names without the dollar sign.
     * @param InitializationEnum $state Uninitialized or potentially initialized.
     * @return self State without those bindings.
     */
    private function withUnbound(array $names, InitializationEnum $state): self
    {
        $initialization = $this->initialization;
        foreach ($names as $name) {
            unset($initialization[$name]);
            if ($state !== $this->unlisted) {
                $initialization[$name] = $state;
            }
        }

        return new self($this->path, array_diff_key($this->variables, array_flip($names)), $initialization, $this->unlisted, $this->heap);
    }
}
