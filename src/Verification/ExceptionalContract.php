<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\ThrowPointData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Heap\HeapScope;
use PHPVerify\Analysis\Type\ThrowableType;
use PHPVerify\Contract\Data\ThrowsClauseData;
use PHPVerify\Contract\ThrowableRegistry;
use PHPVerify\Verification\Data\ExceptionalOutcomeData;

/**
 * Meaning of the Throws declarations of one function, for the function itself and for its callers.
 *
 * Declarations may overlap. An exception is permitted when some declaration matches it, and every declaration that
 * matches it applies: the function establishes the conditions of all declarations its exception may match, and a
 * caller assumes those of all declarations the exception certainly matches.
 */
final readonly class ExceptionalContract
{
    /** @var array<string, list<string>> */
    private array $conditions;

    /** @var array<string, string> */
    private array $names;

    /**
     * @param list<ThrowsClauseData> $clauses Declarations of the function.
     * @param ThrowableRegistry $classes Exception classes of the source.
     * @param \Closure(list<string>, array<string, ExpressionData>): ExpressionData $compile Compiles a conjunction of contract expressions.
     * @param HeapScope $heaps Heap services of contract compilation.
     * @throws UnsupportedException When a declared class is not a supported exception.
     */
    public function __construct(array $clauses, private ThrowableRegistry $classes, private \Closure $compile, private HeapScope $heaps)
    {
        $conditions = $names = [];
        foreach ($clauses as $clause) {
            $class = $classes->matchable($clause->exception);
            $conditions[$class][] = $clause->ensures;
            $names[$class] ??= $clause->exception->toString();
        }
        $this->conditions = $conditions;
        $this->names = $names;
    }

    /**
     * Tells whether every possible class of an exception is declared.
     *
     * @param ThrowableType $exception What is known of its class.
     * @return bool True when the exception is certainly permitted.
     */
    public function permits(ThrowableType $exception): bool
    {
        return array_filter(array_keys($this->conditions), static fn (string $class): bool => $exception->without($class) === null) !== [];
    }

    /**
     * Returns the most specific declared class that certainly permits an exception.
     *
     * @param ThrowableType $exception What is known of its class.
     * @return string|null Fully qualified class name as written, or null when none certainly permits it.
     */
    public function declared(ThrowableType $exception): ?string
    {
        $permitting = array_values(array_filter(array_keys($this->conditions), static fn (string $class): bool => $exception->without($class) === null));
        usort($permitting, fn (string $left, string $right): int => $this->classes->isSubclass($left, $right) ? -1 : 1);

        return $permitting === [] ? null : $this->names[$permitting[0]];
    }

    /**
     * Compiles what the function must establish where an exception leaves it: the conditions of every declaration
     * the exception may match.
     *
     * @param ThrowPointData $throw Exception leaving the function.
     * @param array<string, ExpressionData> $scope Parameters, and `this` where visible.
     * @return ExpressionData Conjunction with its well-definedness condition.
     * @throws UnsupportedException When a condition is unsupported.
     */
    public function ensured(ThrowPointData $throw, array $scope): ExpressionData
    {
        $matching = array_filter($this->conditions, static fn (string $class): bool => $throw->exception->matching($class) !== null, ARRAY_FILTER_USE_KEY);

        return $this->heaps->within($throw->heap, fn (): ExpressionData => ($this->compile)(array_merge(...array_values($matching)), $scope), $throw->path);
    }

    /**
     * Lists the exceptions a caller must expect: one outcome per declared class, without the instances of its
     * declared subclasses, which have outcomes of their own.
     *
     * @return list<ExceptionalOutcomeData> Outcomes that together cover every permitted exception.
     */
    public function outcomes(): array
    {
        return array_map(function (string $class): ExceptionalOutcomeData {
            $certain = array_filter($this->conditions, fn (string $declared): bool => $this->classes->isSubclass($class, $declared), ARRAY_FILTER_USE_KEY);
            $exception = ThrowableType::instanceOf($class, $this->classes);
            foreach (array_diff(array_keys($this->conditions), array_keys($certain)) as $other) {
                $exception = $exception->without($other) ?? throw new \LogicException('A class excludes itself.');
            }

            return new ExceptionalOutcomeData($exception, array_merge(...array_values($certain)));
        }, array_keys($this->conditions));
    }
}
