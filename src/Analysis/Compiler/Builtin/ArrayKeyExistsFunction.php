<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ArrayType;

/**
 * array_key_exists() and its alias key_exists(): whether an array has a key, even with a null value.
 */
final readonly class ArrayKeyExistsFunction implements BuiltinFunctionInterface
{
    use ArrayArgumentTrait;

    /**
     * @param string $name array_key_exists or key_exists.
     */
    public function __construct(private string $name = 'array_key_exists') {}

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
        [$key, $array] = [$arguments[0], self::array($arguments[1], $this->name)];

        return new ExpressionData(SortEnum::Bool, PhpArraySmt::has($array->term, ArrayType::key($key)), SmtBuilder::and($key->safe, $array->safe));
    }
}
