<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ByteStringType;

/**
 * A byte-wise test of a haystack for a needle, such as str_contains(), str_starts_with() and str_ends_with().
 *
 * PHP and SMT agree that every string contains, starts and ends with the empty string.
 */
final readonly class StringPredicateFunction implements BuiltinFunctionInterface
{
    /**
     * @param string $name Global function name.
     * @param string $operator SMT string predicate.
     * @param bool $needleFirst Whether the predicate takes the needle before the haystack, as str.prefixof does.
     */
    public function __construct(private string $name, private string $operator, private bool $needleFirst) {}

    /**
     * Lists the modelled functions.
     *
     * @return list<self> str_contains(), str_starts_with() and str_ends_with().
     */
    public static function defaults(): array
    {
        return [
            new self('str_contains', 'str.contains', false),
            new self('str_starts_with', 'str.prefixof', true),
            new self('str_ends_with', 'str.suffixof', true),
        ];
    }

    /** @inheritDoc */
    public function name(): string
    {
        return $this->name;
    }

    /** @inheritDoc */
    public function accepts(int $arguments): bool
    {
        return $arguments === 2;
    }

    /** @inheritDoc */
    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        [$haystack, $needle] = array_map(static fn (ExpressionData $argument): ExpressionData => $argument->requireSort(new ByteStringType()), $arguments);
        $operands = $this->needleFirst ? [$needle->term, $haystack->term] : [$haystack->term, $needle->term];

        return new ExpressionData(SortEnum::Bool, SmtBuilder::apply($this->operator, ...$operands), SmtBuilder::and($haystack->safe, $needle->safe));
    }
}
