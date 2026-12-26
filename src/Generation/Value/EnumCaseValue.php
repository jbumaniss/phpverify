<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Value;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Type\EnumType;

/**
 * A case of an enum of the analysed source.
 */
final readonly class EnumCaseValue implements ValueInterface
{
    /**
     * @param EnumType $enum Enum declaring the case.
     * @param string $case Case name.
     */
    public function __construct(public EnumType $enum, public string $case) {}

    /** @inheritDoc */
    public function equals(ExpressionData $symbol, ?HeapData $heap = null): string
    {
        $case = $this->enum->case($this->case) ?? throw new \LogicException("No case {$this->case}.");

        return $symbol->sort->identical($symbol->term, $case->convertTo($symbol->sort)->term);
    }

    /** @inheritDoc */
    public function describe(): string
    {
        return "\\{$this->enum->name()}::{$this->case}";
    }
}
