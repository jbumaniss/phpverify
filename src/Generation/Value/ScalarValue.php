<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Value;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\NullType;

/**
 * An int, bool or byte string, or null.
 */
final readonly class ScalarValue implements ValueInterface
{
    /**
     * @param int|bool|string|null $value PHP value.
     */
    public function __construct(public int|bool|string|null $value) {}

    /** @inheritDoc */
    public function equals(ExpressionData $symbol, ?HeapData $heap = null): string
    {
        $value = match (true) {
            $this->value === null => NullType::value(),
            is_int($this->value) => new ExpressionData(SortEnum::Int, SmtBuilder::integer($this->value)),
            is_bool($this->value) => new ExpressionData(SortEnum::Bool, $this->value ? SmtBuilder::true() : SmtBuilder::false()),
            default => new ExpressionData(new ByteStringType(), SmtBuilder::string($this->value)),
        };

        return $symbol->sort->identical($symbol->term, $value->convertTo($symbol->sort)->term);
    }

    /** @inheritDoc */
    public function describe(): string
    {
        return $this->value === null ? 'null' : var_export($this->value, true);
    }
}
