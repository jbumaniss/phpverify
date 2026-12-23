<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Shared semantics of values that are an int or a byte string, represented as `(ikey i)` or `(skey s)`.
 *
 * Identity, truthiness and string conversion are those of the int or string held. Subtypes decide which strings
 * they admit and how a value becomes the key PHP stores when it is used as an array offset.
 */
abstract readonly class AbstractIntStringType implements TypeInterface, IdentityComparableInterface
{
    /**
     * Builds the condition that a held string is admitted.
     *
     * @param string $key SMT term of a value holding a string.
     * @return string Boolean SMT term.
     */
    abstract protected function admitsString(string $key): string;

    /**
     * Converts a value to the key PHP stores when the value is used as an array offset.
     *
     * @param string $term SMT term of a value of this type.
     * @return string Key SMT term.
     */
    abstract public function arrayKey(string $term): string;

    /** @inheritDoc */
    public function smtSort(): string
    {
        return 'Key';
    }

    /** @inheritDoc */
    public function equals(TypeInterface $other): bool
    {
        return $other::class === static::class;
    }

    /**
     * Admits ints within the integer domain and byte strings this type admits.
     *
     * @inheritDoc
     */
    public function domain(string $term, IntegerSemanticsInterface $integers): string
    {
        return PhpArraySmt::bind([$term], fn (string $k): string => SmtBuilder::apply(
            'ite',
            PhpArraySmt::isIntKey($k),
            $integers->domain(SortEnum::Int, "(key_int {$k})"),
            SmtBuilder::and((new ByteStringType())->domain("(key_str {$k})", $integers), $this->admitsString($k)),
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
     * The int 0, the empty string and the string "0" are falsy.
     *
     * @inheritDoc
     */
    public function falsy(string $term): string
    {
        return SmtBuilder::or(
            SmtBuilder::apply('=', $term, PhpArraySmt::intKey('0')),
            SmtBuilder::apply('=', $term, '(skey ' . SmtBuilder::string('') . ')'),
            SmtBuilder::apply('=', $term, '(skey ' . SmtBuilder::string('0') . ')'),
        );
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
     * Compares with an int or a string by identity, without key conversion: an int|string holding "5" is not 5.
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
