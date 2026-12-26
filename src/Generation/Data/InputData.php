<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Data;

use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Generation\Value\ObjectValue;
use PHPVerify\Generation\Value\ValueInterface;
use PHPVerify\Verification\Data\ExplorationData;

/**
 * Concrete arguments of one call, `this` included for instance methods.
 */
final readonly class InputData
{
    /**
     * @param array<string, ValueInterface> $values Value by parameter name, in declaration order.
     * @param string $purpose Why the input was chosen.
     */
    public function __construct(public array $values, public string $purpose) {}

    /**
     * Builds the condition that the explored function was called with these arguments.
     *
     * @param ExplorationData $exploration Explored function.
     * @return string Boolean SMT term.
     */
    public function matches(ExplorationData $exploration): string
    {
        $conditions = [];
        foreach ($this->values as $name => $value) {
            $conditions[] = $value->equals($exploration->signature->parameters[$name], $exploration->entry);
        }

        return SmtBuilder::and(...$conditions, ...$this->identities($exploration));
    }

    /**
     * Builds the conditions that every object is created anew, so that all of them differ.
     *
     * @param ExplorationData $exploration Explored function.
     * @return list<string> Boolean SMT terms.
     */
    private function identities(ExplorationData $exploration): array
    {
        $references = $conditions = [];
        foreach ($this->values as $name => $value) {
            if ($value instanceof ObjectValue && $exploration->entry !== null) {
                foreach ($value->references($exploration->signature->parameters[$name], $exploration->entry) as $position => $reference) {
                    foreach ($references[$value->objects[$position]->type->key] ?? [] as $other) {
                        $conditions[] = SmtBuilder::not(SmtBuilder::apply('=', $reference, $other));
                    }
                    $references[$value->objects[$position]->type->key][] = $reference;
                }
            }
        }

        return $conditions;
    }

    /**
     * Describes the arguments; equal descriptions denote equal inputs.
     *
     * @return string Description such as `$x = 1, $y = null`.
     */
    public function describe(): string
    {
        return implode(', ', array_map(static fn (string $name, ValueInterface $value): string => "\${$name} = " . ($value instanceof ObjectValue ? $value->describe() : $value->code()), array_keys($this->values), $this->values));
    }
}
