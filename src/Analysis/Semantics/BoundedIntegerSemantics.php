<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Semantics;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Policy\IntegerModelPolicy;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Program semantics: every arithmetic result must stay within the machine integer range.
 */
final readonly class BoundedIntegerSemantics implements IntegerSemanticsInterface
{
    /**
     * @param IntegerModelPolicy $model Representable integer range.
     */
    public function __construct(private IntegerModelPolicy $model = new IntegerModelPolicy()) {}

    /**
     * Requires the result to be representable in addition to the operand safety.
     *
     * @param string $term Integer SMT term of the result.
     * @param string $safe Safety condition of the operands.
     * @return ExpressionData Integer expression guarded by the range check.
     */
    public function arithmetic(string $term, string $safe): ExpressionData
    {
        return new ExpressionData(SortEnum::Int, $term, SmtBuilder::and($safe, $this->model->range($term)));
    }

    /**
     * Marks a constant outside the representable range as unsafe.
     *
     * @param int $value Constant value.
     * @return ExpressionData Integer expression; its safety is the literal true or false.
     */
    public function constant(int $value): ExpressionData
    {
        $safe = $this->model->contains($value) ? SmtBuilder::true() : SmtBuilder::false();

        return new ExpressionData(SortEnum::Int, SmtBuilder::integer($value), $safe);
    }

    /**
     * Restricts integer values to the representable range of the model.
     *
     * @param SortEnum $sort Sort of the value.
     * @param string $term SMT term of the value.
     * @return string Boolean SMT term.
     */
    public function domain(SortEnum $sort, string $term): string
    {
        return $this->model->domain($sort, $term);
    }

    /**
     * Delegates the host check to the integer model.
     *
     * @return bool True when the host integer width matches the model.
     */
    public function isSupportedByHost(): bool
    {
        return $this->model->isSupportedByHost();
    }
}
