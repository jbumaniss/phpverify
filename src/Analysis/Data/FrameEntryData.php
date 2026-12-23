<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ObjectType;

/**
 * One resolved modification target: an object identified at the start of the frame, or one property of it.
 */
final readonly class FrameEntryData
{
    /**
     * @param ObjectType $type Class of the object.
     * @param string $reference SMT term of the object's reference, meaningful where $present holds.
     * @param string $present Boolean SMT term that the target denotes an object rather than null.
     * @param PropertyModelData|null $property Property the target covers; null covers every property.
     */
    public function __construct(public ObjectType $type, public string $reference, public string $present, public ?PropertyModelData $property) {}

    /**
     * Lists the properties the target covers.
     *
     * @return list<PropertyModelData> The one declared property, or every property of the class.
     */
    public function properties(): array
    {
        return $this->property === null ? array_values($this->type->model()->properties) : [$this->property];
    }

    /**
     * Builds the condition that this target covers a property of an object.
     *
     * @param string $reference SMT term of the changed object's reference.
     * @param PropertyModelData|null $property Changed property; null for every property.
     * @return string Boolean SMT term.
     */
    public function covers(string $reference, ?PropertyModelData $property): string
    {
        $slot = $this->property === null || ($property !== null && $property->slot() === $this->property->slot());

        return $slot ? SmtBuilder::and($this->present, SmtBuilder::apply('=', $reference, $this->reference)) : SmtBuilder::false();
    }
}
