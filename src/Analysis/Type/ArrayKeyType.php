<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * An array key as PHP stores it: an int, or a string that is not a canonical decimal int.
 *
 * Only keys read from an array, such as `foreach` keys, have this type; declared values use `IntStringType`.
 * Keys are compared by identity with ints and strings, used as offsets as they are and converted to strings;
 * arithmetic on them requires an `int` and gives unknown.
 */
final readonly class ArrayKeyType extends AbstractIntStringType
{
    /** @inheritDoc */
    public function name(): string
    {
        return 'array-key';
    }

    /**
     * Admits only strings that PHP would not convert to an int key.
     *
     * @inheritDoc
     */
    protected function admitsString(string $key): string
    {
        return SmtBuilder::apply('=', PhpArraySmt::stringKey("(key_str {$key})"), $key);
    }

    /** @inheritDoc */
    public function arrayKey(string $term): string
    {
        return $term;
    }

    /**
     * Accepts keys and ints, which are keys as they are; strings are not accepted, since a string such as "5" is
     * not the key it converts to.
     *
     * @inheritDoc
     */
    public function accept(ExpressionData $value): ExpressionData
    {
        return $value->sort === SortEnum::Int
            ? new ExpressionData($this, PhpArraySmt::intKey($value->term), $value->safe)
            : $value->requireSort($this);
    }
}
