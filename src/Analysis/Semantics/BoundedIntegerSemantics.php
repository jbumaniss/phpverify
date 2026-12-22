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
}
