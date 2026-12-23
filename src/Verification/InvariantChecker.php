<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\ObjectType;

/**
 * Compiles class invariants of objects in a given object state.
 *
 * Invariants hold in visible states: a function assumes them of its receiver and object parameters on entry and of
 * the objects a call receives, passes and returns once it returns; it must establish them for those objects before
 * every call and at every return. Objects read from properties are never assumed to satisfy them, since a method
 * further up the call stack may be changing them.
 */
class InvariantChecker
{
    /**
     * @param ExpressionCompiler $compiler Contract compiler, whose heap services evaluate the invariants.
     */
    public function __construct(private readonly ExpressionCompiler $compiler) {}

    /**
     * Tells whether a value is an object of a class that declares invariants.
     *
     * @param ExpressionData $value Value of any type.
     * @return bool True when invariants apply to it.
     */
    public function applies(ExpressionData $value): bool
    {
        return (ObjectType::of($value->sort)?->model()->invariants ?? []) !== [];
    }

    /**
     * Builds the condition that a value, if an object, satisfies its class invariants in an object state.
     *
     * @param ExpressionData $value Value of any type; null and values of other types satisfy it trivially.
     * @param HeapData $heap Object state.
     * @param string $path Path condition under which the invariants are evaluated.
     * @return string Boolean SMT term, including the invariants' well-definedness.
     */
    public function holds(ExpressionData $value, HeapData $heap, string $path = 'true'): string
    {
        $type = ObjectType::of($value->sort);
        $invariants = $type?->model()->invariants ?? [];
        if ($type === null || $invariants === []) {
            return SmtBuilder::true();
        }

        $object = $value->sort instanceof NullableType ? new ExpressionData($type, SmtBuilder::nonNull($value->term)) : new ExpressionData($type, $value->term);
        $terms = array_map(fn ($invariant): string => $this->compiler->heaps()->within($heap, function () use ($invariant, $object): string {
            $compiled = $this->compiler->compile($invariant, ['this' => $object]);

            return SmtBuilder::and($compiled->safe, $compiled->term);
        }, $path), $invariants);
        $holds = SmtBuilder::and(...$terms);

        return $value->sort instanceof NullableType ? SmtBuilder::or($value->sort->nullness($value->term), $holds) : $holds;
    }

    /**
     * Builds the condition that a value satisfies its class invariants where the class is trusted, as an assumption.
     *
     * @param ExpressionData $value Value of any type.
     * @param HeapData $heap Object state.
     * @return string Boolean SMT term; true when the value's class is not trusted.
     */
    public function assumed(ExpressionData $value, HeapData $heap): string
    {
        $type = ObjectType::of($value->sort);

        return $type !== null && $this->applies($value) && $this->compiler->heaps()->trusts($type->model()) ? $this->holds($value, $heap) : SmtBuilder::true();
    }
}
