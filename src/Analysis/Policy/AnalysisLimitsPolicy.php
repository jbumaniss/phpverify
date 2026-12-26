<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Policy;

use PHPVerify\Analysis\Data\ExpressionData;

/**
 * Exploration bounds that keep analysis finite; pass values or override the methods.
 */
class AnalysisLimitsPolicy
{
    /**
     * @param int $steps Maximum statement executions and variable updates across all paths.
     * @param int $termLength Maximum size in bytes of a compiled expression: its term plus its safety condition.
     * @param int $expressionNodes Maximum number of AST nodes in one evaluated statement expression.
     * @param int $accumulatedLength Maximum size in bytes of everything one function accumulates across all paths.
     */
    public function __construct(
        private readonly int $steps = 2048,
        private readonly int $termLength = 65536,
        private readonly int $expressionNodes = 4096,
        private readonly int $accumulatedLength = 16777216,
    ) {}

    /**
     * Returns the maximum number of statement executions and variable updates across all paths.
     *
     * @return int Positive step budget.
     */
    public function maxSteps(): int
    {
        return $this->steps;
    }

    /**
     * Returns the maximum size of a compiled expression: its term plus its safety condition.
     *
     * @return int Size in bytes.
     */
    public function maxTermLength(): int
    {
        return $this->termLength;
    }

    /**
     * Returns the maximum number of AST nodes traversed in one evaluated statement expression.
     *
     * @return int Positive node budget.
     */
    public function maxExpressionNodes(): int
    {
        return $this->expressionNodes;
    }

    /**
     * Returns the maximum size of the path conditions, obligations, values, object state and instantiated contracts one
     * function accumulates across all paths. Analysis needs several times this size as PHP memory.
     *
     * @return int Size in bytes.
     */
    public function maxAccumulatedLength(): int
    {
        return $this->accumulatedLength;
    }

    /**
     * Tells whether a compiled expression stays within the size limit.
     *
     * @param ExpressionData $expression Compiled expression or sub-expression.
     * @return bool True when its term and safety condition fit in maxTermLength().
     */
    public function allowsExpression(ExpressionData $expression): bool
    {
        return $this->allowsExpressions([$expression]);
    }

    /**
     * Tells whether expressions compiled for one expression, such as the arguments of a call, together stay within the size limit.
     *
     * @param list<ExpressionData> $expressions Compiled expressions.
     * @return bool True when their terms and safety conditions together fit in maxTermLength().
     */
    public function allowsExpressions(array $expressions): bool
    {
        $size = 0;
        foreach ($expressions as $expression) {
            $size += strlen($expression->term) + strlen($expression->safe);
        }

        return $size <= $this->maxTermLength();
    }
}
