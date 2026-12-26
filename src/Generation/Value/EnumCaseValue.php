<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Value;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Type\EnumType;
use PHPVerify\Analysis\Type\TypeInterface;

/**
 * A case of an enum of the analysed source.
 */
final readonly class EnumCaseValue implements TermValueInterface
{
    /**
     * @param EnumType $enum Enum declaring the case.
     * @param string $case Case name.
     */
    public function __construct(public EnumType $enum, public string $case) {}

    /** @inheritDoc */
    public function equals(ExpressionData $symbol, ?HeapData $heap = null): string
    {
        return $symbol->sort->identical($symbol->term, $this->term($symbol->sort));
    }

    /** @inheritDoc */
    public function term(TypeInterface $type): string
    {
        $case = $this->enum->case($this->case) ?? throw new \LogicException("No case {$this->case}.");

        return $case->convertTo($type)->term;
    }

    /** @inheritDoc */
    public function code(): string
    {
        return "\\{$this->enum->name()}::{$this->case}";
    }
}
