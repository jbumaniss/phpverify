<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * What isset(), empty() and ?? know about a tested expression: where it exists, and its value there.
 */
final readonly class PresenceData
{
    /**
     * @param string $exists Boolean SMT term: where the expression exists.
     * @param ExpressionData|null $value Value, meaningful where it exists; null when it never exists.
     */
    public function __construct(public string $exists, public ?ExpressionData $value) {}

    /**
     * Describes an expression that certainly does not exist.
     *
     * @return self Absent expression.
     */
    public static function absent(): self
    {
        return new self(SmtBuilder::false(), null);
    }

    /**
     * Describes an expression that certainly exists.
     *
     * @param ExpressionData $value Its value.
     * @return self Present expression.
     */
    public static function present(ExpressionData $value): self
    {
        return new self(SmtBuilder::true(), $value);
    }

    /**
     * Builds the condition that the expression exists and is not null, as isset() tests.
     *
     * @return string Boolean SMT term.
     */
    public function isSet(): string
    {
        return $this->value === null
            ? SmtBuilder::false()
            : SmtBuilder::and($this->exists, SmtBuilder::not($this->value->sort->nullness($this->value->term)));
    }

    /**
     * Returns the safety condition of evaluating the expression's operands.
     *
     * @return string Boolean SMT term.
     */
    public function safe(): string
    {
        return $this->value?->safe ?? SmtBuilder::true();
    }
}
