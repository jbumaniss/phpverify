<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Value;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\ObjectType;

/**
 * An object as its verified constructor leaves it, with its complete state.
 */
final readonly class ObjectValue implements ValueInterface
{
    /**
     * @param ObjectType $type Class.
     * @param array<string, ValueInterface> $arguments Constructor arguments by parameter name, in declaration order.
     * @param array<string, ValueInterface> $state Established value by property name, except for held arguments.
     * @param array<string, string> $held Name of the constructor argument, itself an object, by the property holding it.
     */
    public function __construct(public ObjectType $type, public array $arguments, public array $state, public array $held = []) {}

    /** @inheritDoc */
    public function equals(ExpressionData $symbol, ?HeapData $heap = null): string
    {
        if ($heap === null) {
            throw new \LogicException('No heap.');
        }
        $reference = $symbol->sort instanceof NullableType ? SmtBuilder::nonNull($symbol->term) : $symbol->term;
        $conditions = [$symbol->sort instanceof NullableType ? SmtBuilder::not($symbol->sort->nullness($symbol->term)) : SmtBuilder::true()];
        foreach ($this->type->model()->properties as $name => $property) {
            $value = $this->state[$name] ?? $this->arguments[$this->held[$name]];
            $conditions[] = $heap->isInitialized($property, $reference);
            $conditions[] = $value->equals(new ExpressionData($property->type, $heap->read($property, $reference)), $heap);
        }

        return SmtBuilder::and(...$conditions);
    }

    /**
     * Lists the references through which this object and the objects it holds are reached.
     *
     * @param string $path Identifies this object among those of one input.
     * @param ExpressionData $symbol Symbolic value denoting this object.
     * @param HeapData $heap Object state.
     * @return list<array{string, string, string}> Identity of the object, key of its class and reference.
     */
    public function references(string $path, ExpressionData $symbol, HeapData $heap): array
    {
        $reference = $symbol->sort instanceof NullableType ? SmtBuilder::nonNull($symbol->term) : $symbol->term;
        $references = [[$path, $this->type->key, $reference]];
        foreach ($this->held as $name => $argument) {
            $property = $this->type->model()->properties[$name];
            $value = $this->arguments[$argument];
            if ($value instanceof self) {
                array_push($references, ...$value->references("{$path}/{$argument}", new ExpressionData($property->type, $heap->read($property, $reference)), $heap));
            }
        }

        return $references;
    }

    /** @inheritDoc */
    public function code(): string
    {
        return "new \\{$this->type->name()}(" . implode(', ', array_map(static fn (ValueInterface $value): string => $value->code(), $this->arguments)) . ')';
    }
}
