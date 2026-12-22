<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Collects path conditions that must be unsatisfiable for a function to be verifiable.
 */
final class ProofObligationCollector
{
    /** @var array<string, list<string>> */
    private array $conditions = [];

    /**
     * Records a path condition that violates the given property.
     *
     * @param ObligationEnum $obligation Violated property.
     * @param string $path SMT path condition reaching the violation.
     */
    public function add(ObligationEnum $obligation, string $path): void
    {
        $this->conditions[$obligation->name][] = $path;
    }

    /**
     * Records that the expression may be unsafe on the path and returns the path assuming it is safe.
     *
     * @param string $path SMT path condition before evaluating the expression.
     * @param ExpressionData $expression Compiled expression with its safety condition.
     * @return string Path condition strengthened with the expression's safety.
     */
    public function assumeSafe(string $path, ExpressionData $expression): string
    {
        if (!$expression->isSafe()) {
            $this->add(ObligationEnum::IntegerSafety, SmtBuilder::and($path, SmtBuilder::not($expression->safe)));
        }

        return SmtBuilder::and($path, $expression->safe);
    }

    /**
     * Lists the recorded violating path conditions of a property.
     *
     * @param ObligationEnum $obligation Property to look up.
     * @return list<string> SMT path conditions; empty when none were recorded.
     */
    public function conditions(ObligationEnum $obligation): array
    {
        return $this->conditions[$obligation->name] ?? [];
    }
}
