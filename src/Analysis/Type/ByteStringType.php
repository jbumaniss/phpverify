<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * PHP string: a sequence of bytes, modelled as an SMT string whose characters are all in the range 0 to 255.
 *
 * Lengths and offsets count bytes, as strlen() and `$s[$i]` do; no encoding such as UTF-8 is assumed.
 */
final readonly class ByteStringType implements TypeInterface, OffsetReadableInterface
{
    /** @inheritDoc */
    public function name(): string
    {
        return 'String';
    }

    /** @inheritDoc */
    public function smtSort(): string
    {
        return 'String';
    }

    /** @inheritDoc */
    public function equals(TypeInterface $other): bool
    {
        return $other instanceof self;
    }

    /**
     * Admits byte strings whose length is an integer of the model, as every PHP string's is.
     *
     * @inheritDoc
     */
    public function domain(string $term, IntegerSemanticsInterface $integers): string
    {
        return SmtBuilder::and(SmtBuilder::byteString($term), $integers->domain(SortEnum::Int, self::length($term)));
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
     * The empty string and "0" are falsy.
     *
     * @inheritDoc
     */
    public function falsy(string $term): string
    {
        return SmtBuilder::or(SmtBuilder::apply('=', $term, SmtBuilder::string('')), SmtBuilder::apply('=', $term, SmtBuilder::string('0')));
    }

    /** @inheritDoc */
    public function stringValue(string $term): string
    {
        return $term;
    }

    /** @inheritDoc */
    public function accept(ExpressionData $value): ExpressionData
    {
        return $value->requireSort($this);
    }

    /**
     * Reads the one-byte string at an int offset; a negative offset counts from the end.
     *
     * PHP warns and returns "" for an offset outside the string, so the read is safe only within it.
     *
     * @inheritDoc
     */
    public function readOffset(ExpressionData $container, ExpressionData $offset, ExpressionCompiler $compiler): ExpressionData
    {
        $string = $container->requireSort($this);
        $index = $offset->requireSort(SortEnum::Int);
        $s = SmtBuilder::unusedName('s!', [$string->term, $index->term]);
        $i = SmtBuilder::unusedName('i!', [$string->term, $index->term]);
        $length = self::length($s);
        $position = SmtBuilder::apply('ite', SmtBuilder::apply('<', $i, '0'), SmtBuilder::apply('+', $length, $i), $i);
        $within = SmtBuilder::and(SmtBuilder::apply('<=', SmtBuilder::apply('-', $length), $i), SmtBuilder::apply('<', $i, $length));
        $bind = static fn (string $body): string => SmtBuilder::let($s, $string->term, SmtBuilder::let($i, $index->term, $body));

        return new ExpressionData(
            $this,
            $bind(SmtBuilder::apply('str.at', $s, $position)),
            SmtBuilder::and($string->safe, $index->safe, $bind($within)),
        );
    }

    /**
     * Builds the byte length of a string.
     *
     * @param string $term SMT string term.
     * @return string Integer SMT term.
     */
    public static function length(string $term): string
    {
        return SmtBuilder::apply('str.len', $term);
    }
}
