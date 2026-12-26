<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Smt\SmtBuilder;

use PHPVerify\Analysis\Data\ExpressionData;

/**
 * Return type of functions that return no value. It is distinct from null, although PHP evaluates such a call to
 * null: no value converts to or from it, so a result that does not exist is never used as a value, only as false
 * where a truth value is needed.
 */
final readonly class VoidType extends AbstractOpaqueType
{
    /**
     * Returns the absence of a value.
     *
     * @return ExpressionData Result of a completed void function.
     */
    public static function value(): ExpressionData
    {
        return new ExpressionData(new self(), self::TERM);
    }

    /** @inheritDoc */
    public function name(): string
    {
        return 'void';
    }

    /** @inheritDoc */
    public function equals(TypeInterface $other): bool
    {
        return $other instanceof self;
    }

    /** @inheritDoc */
    public function accept(ExpressionData $value): ExpressionData
    {
        throw $this->unsupported('the type of a value');
    }

    /**
     * Treats the value of a void call as the null it is, so that `$condition && save();` can be written as a statement.
     *
     * @param string $term Unused.
     * @return string Condition that always holds.
     */
    public function falsy(string $term): string
    {
        return SmtBuilder::true();
    }
}
