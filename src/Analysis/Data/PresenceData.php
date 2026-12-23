<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * What isset(), empty() and ?? know about a tested expression: where it exists, its value there, and whether
 * evaluating its offsets is safe.
 *
 * Evaluation safety is kept apart from the value: PHP evaluates every offset of a tested element, even where its
 * container does not exist.
 */
final readonly class PresenceData
{
    /**
     * @param string $exists Boolean SMT term: where the expression exists.
     * @param ExpressionData|null $value Value without a safety condition, meaningful where it exists; null when it never exists.
     * @param string $safe Boolean SMT term: where evaluating the expression's offsets is safe.
     */
    public function __construct(public string $exists, public ?ExpressionData $value, public string $safe) {}

    /**
     * Describes an expression that certainly does not exist.
     *
     * @param string|null $safe Boolean SMT term: where evaluating its offsets is safe; null when it has none.
     * @return self Absent expression.
     */
    public static function absent(?string $safe = null): self
    {
        return new self(SmtBuilder::false(), null, $safe ?? SmtBuilder::true());
    }

    /**
     * Describes an expression that certainly exists; its value's safety becomes the evaluation safety.
     *
     * @param ExpressionData $value Its value.
     * @return self Present expression.
     */
    public static function present(ExpressionData $value): self
    {
        return new self(SmtBuilder::true(), $value->withoutSafety(), $value->safe);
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
}
