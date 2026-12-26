<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Exception\UndefinedVariableException;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Collects path conditions that must be unsatisfiable for a function to be verifiable.
 */
final class ProofObligationCollector
{
    /** @var array<string, list<string>> */
    private array $conditions = [];

    /**
     * @param SymbolicSizeBudget $size Budget charged for every recorded condition.
     */
    public function __construct(private readonly SymbolicSizeBudget $size = new SymbolicSizeBudget()) {}

    /**
     * Records a path condition that violates the given property.
     *
     * @param ObligationEnum $obligation Violated property.
     * @param string $path SMT path condition reaching the violation.
     */
    public function add(ObligationEnum $obligation, string $path): void
    {
        $this->size->reserve($path);
        $this->conditions[$obligation->name][] = $path;
    }

    /**
     * Records the paths on which the expression's safety condition may fail as violations of a property.
     *
     * @param ObligationEnum $obligation Property the safety condition establishes.
     * @param string $path SMT path condition on which the expression is evaluated.
     * @param ExpressionData $expression Compiled expression with its safety condition.
     */
    public function requireSafe(ObligationEnum $obligation, string $path, ExpressionData $expression): void
    {
        if (!$expression->isSafe()) {
            $this->addViolation($obligation, $path, $expression->safe);
        }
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
        return $this->assumeEstablished(ObligationEnum::IntegerSafety, $path, $expression->safe);
    }

    /**
     * Records that the condition may fail on the path and returns the path assuming it holds.
     *
     * @param ObligationEnum $obligation Property the condition establishes.
     * @param string $path SMT path condition on which the condition is required.
     * @param string $condition Boolean SMT condition.
     * @return string Path condition strengthened with the condition.
     */
    public function assumeEstablished(ObligationEnum $obligation, string $path, string $condition): string
    {
        if ($condition === SmtBuilder::true()) {
            return $path;
        }

        $this->addViolation($obligation, $path, $condition);

        return SmtBuilder::and($path, $condition);
    }

    /**
     * Records that the condition may fail on the path.
     *
     * @param ObligationEnum $obligation Property the condition establishes.
     * @param string $path SMT path condition on which the condition is required.
     * @param string $condition Boolean SMT condition.
     */
    public function addViolation(ObligationEnum $obligation, string $path, string $condition): void
    {
        $this->size->reserve($path, $condition);
        $this->conditions[$obligation->name][] = SmtBuilder::and($path, SmtBuilder::not($condition));
    }

    /**
     * Runs a compilation, turning a read of an undefined variable into an initialization obligation on the path.
     *
     * @param string $path SMT path condition reaching the compiled expression.
     * @param \Closure(): ExpressionData $compilation Compilation to run.
     * @return ExpressionData|null Compiled expression, or null when an undefined variable is read.
     */
    public function initialized(string $path, \Closure $compilation): ?ExpressionData
    {
        try {
            return $compilation();
        } catch (UndefinedVariableException) {
            $this->add(ObligationEnum::VariableInitialization, $path);

            return null;
        }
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
