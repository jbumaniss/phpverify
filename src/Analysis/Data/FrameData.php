<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * What one function may change: its resolved modification targets, identified at entry, and every object it creates.
 */
final readonly class FrameData
{
    /**
     * @param list<FrameEntryData> $entries Declared targets resolved with entry identities.
     * @param string $fresh SMT term of the allocation counter at entry: objects at or above it are new.
     */
    public function __construct(public array $entries, public string $fresh) {}

    /**
     * Builds the condition that a change of a property, or of every property, of an object is allowed.
     *
     * Aliases are resolved by identity: a change through any reference is allowed exactly when the object is new or declared.
     *
     * @param string $reference SMT term of the changed object's reference.
     * @param PropertyModelData|null $property Changed property; null for every property.
     * @return string Boolean SMT term.
     */
    public function allows(string $reference, ?PropertyModelData $property): string
    {
        return SmtBuilder::or(
            SmtBuilder::apply('>=', $reference, $this->fresh),
            ...array_map(static fn (FrameEntryData $entry): string => $entry->covers($reference, $property), $this->entries),
        );
    }
}
