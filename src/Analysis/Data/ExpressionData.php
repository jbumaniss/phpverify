<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Compiled expression: SMT term, its sort and the condition under which evaluating it is safe.
 */
final readonly class ExpressionData
{
    public string $safe;

    /**
     * @param SortEnum $sort Value domain of the term.
     * @param string $term SMT term denoting the value.
     * @param string|null $safe SMT condition for safe evaluation; null means always safe.
     */
    public function __construct(
        public SortEnum $sort,
        public string $term,
        ?string $safe = null,
    ) {
        $this->safe = $safe ?? SmtBuilder::true();
    }

    /**
     * Asserts the expression has the given sort.
     *
     * @param SortEnum $sort Required sort.
     * @return self This expression.
     * @throws UnsupportedException When the sort differs.
     */
    public function requireSort(SortEnum $sort): self
    {
        return $this->sort === $sort
            ? $this
            : throw new UnsupportedException("Expected {$sort->value}, got {$this->sort->value}.");
    }

    /**
     * Tells whether evaluation is unconditionally safe.
     *
     * @return bool True when the safety condition is the true literal.
     */
    public function isSafe(): bool
    {
        return $this->safe === SmtBuilder::true();
    }

    /**
     * Returns the same value without its safety condition, for use once the path implies it.
     *
     * @return self Expression that is unconditionally safe.
     */
    public function withoutSafety(): self
    {
        return new self($this->sort, $this->term);
    }
}
