<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Any int or byte string, as the PHPDoc types `int|string` and `array-key` declare: "5" and 5 are different values.
 *
 * Used as an array offset, a value goes through PHP's key conversion, so "5" addresses the key 5.
 */
final readonly class IntStringType extends AbstractIntStringType
{
    /** @inheritDoc */
    public function name(): string
    {
        return 'int|string';
    }

    /**
     * Admits every byte string.
     *
     * @inheritDoc
     */
    protected function admitsString(string $key): string
    {
        return SmtBuilder::true();
    }

    /** @inheritDoc */
    public function arrayKey(string $term): string
    {
        return PhpArraySmt::bind([$term], static fn (string $k): string => SmtBuilder::apply(
            'ite',
            PhpArraySmt::isIntKey($k),
            $k,
            PhpArraySmt::stringKey("(key_str {$k})"),
        ));
    }

    /**
     * Accepts ints, strings and stored keys, which are ints or strings as they are.
     *
     * @inheritDoc
     */
    public function accept(ExpressionData $value): ExpressionData
    {
        return match (true) {
            $value->sort === SortEnum::Int => new ExpressionData($this, PhpArraySmt::intKey($value->term), $value->safe),
            $value->sort instanceof ByteStringType => new ExpressionData($this, "(skey {$value->term})", $value->safe),
            $value->sort instanceof AbstractIntStringType => new ExpressionData($this, $value->term, $value->safe),
            default => $value->requireSort($this),
        };
    }
}
