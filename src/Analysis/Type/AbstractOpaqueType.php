<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Type whose values have no solver representation: they can be held and passed on, but not compared, converted or stored.
 */
abstract readonly class AbstractOpaqueType implements TypeInterface
{
    /** Never declared to the solver, so a term that reaches it by mistake is an error, not a proof. */
    protected const string TERM = '|opaque|';

    /** @inheritDoc */
    public function smtSort(): string
    {
        throw $this->unsupported('stored where the solver needs it');
    }

    /** @inheritDoc */
    public function domain(string $term, IntegerSemanticsInterface $integers): string
    {
        return SmtBuilder::true();
    }

    /** @inheritDoc */
    public function nullness(string $term): string
    {
        throw $this->unsupported('tested for null');
    }

    /** @inheritDoc */
    public function withoutNull(ExpressionData $value): ?ExpressionData
    {
        throw $this->unsupported('tested for null');
    }

    /** @inheritDoc */
    public function falsy(string $term): string
    {
        throw $this->unsupported('tested as a condition');
    }

    /** @inheritDoc */
    public function stringValue(string $term): string
    {
        throw $this->unsupported('converted to a string');
    }

    /** @inheritDoc */
    public function identical(string $left, string $right): string
    {
        throw $this->unsupported('compared');
    }

    /**
     * Describes an operation the type does not support.
     *
     * @param string $use Attempted use.
     * @return UnsupportedException Exception to throw.
     */
    protected function unsupported(string $use): UnsupportedException
    {
        return new UnsupportedException("Unsupported use of {$this->name()}: it cannot be {$use}.");
    }
}
