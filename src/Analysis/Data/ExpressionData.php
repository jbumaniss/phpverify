<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\TypeInterface;

/**
 * Compiled expression: SMT term, its sort and the condition under which evaluating it is safe.
 */
final readonly class ExpressionData
{
    public string $safe;

    /**
     * @param TypeInterface $sort Type of the term's value.
     * @param string $term SMT term denoting the value.
     * @param string|null $safe SMT condition for safe evaluation; null means always safe.
     */
    public function __construct(
        public TypeInterface $sort,
        public string $term,
        ?string $safe = null,
    ) {
        $this->safe = $safe ?? SmtBuilder::true();
    }

    /**
     * Asserts the expression has the given type.
     *
     * @param TypeInterface $sort Required type.
     * @return self This expression.
     * @throws UnsupportedException When the type differs.
     */
    public function requireSort(TypeInterface $sort): self
    {
        return $this->sort->equals($sort)
            ? $this
            : throw new UnsupportedException("Expected {$sort->name()}, got {$this->sort->name()}.");
    }

    /**
     * Converts the expression to a type that accepts its values unchanged, such as a declared return type.
     *
     * @param TypeInterface $type Target type.
     * @return self Expression of the target type.
     * @throws UnsupportedException When the target type does not accept the expression's values.
     */
    public function convertTo(TypeInterface $type): self
    {
        return $type->accept($this);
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
