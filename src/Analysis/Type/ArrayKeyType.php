<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * An array key as PHP stores it: an int, or a string that is not a canonical decimal int.
 *
 * Keys are compared by identity with ints and strings, used as offsets and converted to strings; arithmetic on
 * them requires an `int` and gives unknown.
 */
final readonly class ArrayKeyType implements TypeInterface, IdentityComparableInterface
{
    /** @inheritDoc */
    public function name(): string
    {
        return 'array-key';
    }

    /** @inheritDoc */
    public function smtSort(): string
    {
        return 'Key';
    }

    /** @inheritDoc */
    public function equals(TypeInterface $other): bool
    {
        return $other instanceof self;
    }

    /**
     * Admits int keys within the integer domain and byte-string keys that PHP would not convert to an int.
     *
     * @inheritDoc
     */
    public function domain(string $term, IntegerSemanticsInterface $integers): string
    {
        return PhpArraySmt::bind([$term], static fn (string $k): string => SmtBuilder::apply(
            'ite',
            PhpArraySmt::isIntKey($k),
            $integers->domain(SortEnum::Int, "(key_int {$k})"),
            SmtBuilder::and(
                (new ByteStringType())->domain("(key_str {$k})", $integers),
                SmtBuilder::apply('=', PhpArraySmt::stringKey("(key_str {$k})"), $k),
            ),
        ));
    }

    /** @inheritDoc */
    public function nullness(string $term): string
    {
        return SmtBuilder::false();
    }

    /** @inheritDoc */
    public function withoutNull(ExpressionData $value): ExpressionData
    {
        return $value->requireSort($this);
    }

    /**
     * The int key 0 and the empty string key are falsy; "0" is always stored as the int 0.
     *
     * @inheritDoc
     */
    public function falsy(string $term): string
    {
        return SmtBuilder::or(SmtBuilder::apply('=', $term, PhpArraySmt::intKey('0')), SmtBuilder::apply('=', $term, '(skey ' . SmtBuilder::string('') . ')'));
    }

    /** @inheritDoc */
    public function stringValue(string $term): string
    {
        return PhpArraySmt::bind([$term], static fn (string $k): string => SmtBuilder::apply(
            'ite',
            PhpArraySmt::isIntKey($k),
            SortEnum::Int->stringValue("(key_int {$k})"),
            "(key_str {$k})",
        ));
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

    /**
     * Compares a key with an int or a string by identity: `$key === "5"` is false, as in PHP, because the key
     * "5" is stored as the int 5.
     *
     * @inheritDoc
     */
    public function identicalTo(string $term, ExpressionData $other): ?string
    {
        return match (true) {
            $other->sort === SortEnum::Int => SmtBuilder::apply('=', $term, PhpArraySmt::intKey($other->term)),
            $other->sort instanceof ByteStringType => SmtBuilder::apply('=', $term, "(skey {$other->term})"),
            default => null,
        };
    }

    /** @inheritDoc */
    public function identical(string $left, string $right): string
    {
        return SmtBuilder::apply('=', $left, $right);
    }
}
