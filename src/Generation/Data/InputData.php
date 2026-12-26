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
     * Builds the conditions that every object is created anew: references to one object are equal, all others differ.
     *
     * @param ExplorationData $exploration Explored function.
     * @return list<string> Boolean SMT terms.
     */
    private function identities(ExplorationData $exploration): array
    {
        $references = $conditions = [];
        foreach ($this->values as $name => $value) {
            if ($value instanceof ObjectValue && $exploration->entry !== null) {
                array_push($references, ...$value->references($name, $exploration->signature->parameters[$name], $exploration->entry));
            }
        }
        foreach ($references as $index => [$object, $class, $reference]) {
            foreach (array_slice($references, $index + 1) as [$otherObject, $otherClass, $otherReference]) {
                if ($class === $otherClass) {
                    $same = SmtBuilder::apply('=', $reference, $otherReference);
                    $conditions[] = $object === $otherObject ? $same : SmtBuilder::not($same);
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
        return implode(', ', array_map(static fn (string $name, ValueInterface $value): string => "\${$name} = {$value->code()}", array_keys($this->values), $this->values));
    }
}
