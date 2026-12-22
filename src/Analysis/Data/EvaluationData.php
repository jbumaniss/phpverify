<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

/**
 * Result of evaluating an expression with side effects: the state after its updates and its value.
 */
final readonly class EvaluationData
{
    /**
     * @param SymbolicStateData $state State after the expression's variable updates, with their safety assumed on the path.
     * @param ExpressionData $value Value of the expression with the safety condition of its remaining operations.
     */
    public function __construct(
        public SymbolicStateData $state,
        public ExpressionData $value,
    ) {}
}
