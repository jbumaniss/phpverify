<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Value;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Generation\Data\ObjectStateData;
use PHPVerify\Generation\Data\SetupCallData;

/**
 * An object as its verified constructor and the verified method calls after it leave it, with its complete state.
 *
 * The state is a graph: an object reachable in several ways is listed once, so aliases are never mistaken for equal objects.
 */
final readonly class ObjectValue implements ValueInterface
{
    /** Class of the object. */
    public ObjectType $type;

    /**
     * @param array<string, ValueInterface> $arguments Constructor arguments by parameter name, in declaration order.
     * @param non-empty-list<ObjectStateData> $objects This object, then every further one reachable from it, in the order in which properties first refer to them.
     * @param list<SetupCallData> $calls Method calls after the constructor, in order.
     */
    public function __construct(public array $arguments, public array $objects, public array $calls = [])
    {
        $this->type = $objects[0]->type;
    }

    /** @inheritDoc */
    public function equals(ExpressionData $symbol, ?HeapData $heap = null): string
    {
        return SmtBuilder::and(...$this->trace($symbol, $heap ?? throw new \LogicException('No heap.'))[0]);
    }

    /**
     * Lists the references through which this object and the objects it holds are reached.
     *
     * @param ExpressionData $symbol Symbolic value denoting this object.
     * @param HeapData $heap Object state.
     * @return list<string> SMT term by position in the list of objects.
     */
    public function references(ExpressionData $symbol, HeapData $heap): array
    {
        return $this->trace($symbol, $heap)[1];
    }

    /**
     * Follows the properties of all objects.
     *
     * @param ExpressionData $symbol Symbolic value denoting this object.
     * @param HeapData $heap Object state.
     * @return array{list<string>, list<string>} Conditions of the state, except that distinct objects have distinct references, and the reference of each object.
     */
    private function trace(ExpressionData $symbol, HeapData $heap): array
    {
        $references = [self::reference($symbol)];
        $conditions = [self::isPresent($symbol)];
        foreach ($this->objects as $position => $object) {
            foreach ($object->type->model()->properties as $name => $property) {
                $value = new ExpressionData($property->type, $heap->read($property, $references[$position]));
                $conditions[] = $heap->isInitialized($property, $references[$position]);
                $held = $object->held[$name] ?? null;
                if ($held === null) {
                    $conditions[] = $object->values[$name]->equals($value, $heap);
                    continue;
                }
                $conditions[] = self::isPresent($value);
                if (isset($references[$held])) {
                    $conditions[] = SmtBuilder::apply('=', self::reference($value), $references[$held]);
                } else {
                    $references[$held] = self::reference($value);
                }
            }
        }

        return [$conditions, $references];
    }

    /**
     * Returns the reference of a value that is not null.
     *
     * @param ExpressionData $value Object or nullable object.
     * @return string SMT term.
     */
    public static function reference(ExpressionData $value): string
    {
        return $value->sort instanceof NullableType ? SmtBuilder::nonNull($value->term) : $value->term;
    }

    /**
     * Builds the condition that a value is not null.
     *
     * @param ExpressionData $value Object or nullable object.
     * @return string Boolean SMT term.
     */
    public static function isPresent(ExpressionData $value): string
    {
        return $value->sort instanceof NullableType ? SmtBuilder::not($value->sort->nullness($value->term)) : SmtBuilder::true();
    }

    /**
     * Identifies the state, however it was reached: equal for objects no code can tell apart by their properties
     * and by which of these hold the same object.
     *
     * @return string Identity among states.
     */
    public function state(): string
    {
        return implode("\n", array_map(static function (ObjectStateData $object): string {
            $properties = array_map(
                static fn (string $name): string => "{$name}: " . (isset($object->held[$name]) ? "#{$object->held[$name]}" : self::exact($object->values[$name])),
                array_keys($object->type->model()->properties),
            );

            return "{$object->type->key} " . implode(', ', $properties);
        }, $this->objects));
    }

    /**
     * Identifies a value, including the next keys of arrays, which their elements do not tell.
     *
     * @param ValueInterface $value Value of a property or element.
     * @return string Identity.
     */
    private static function exact(ValueInterface $value): string
    {
        return $value instanceof ArrayValue
            ? $value->code() . ' next ' . ($value->next ?? '?') . ' (' . implode(', ', array_map(self::exact(...), $value->elements)) . ')'
            : $value->code();
    }

    /** @inheritDoc */
    public function code(): string
    {
        return $this->calls === [] ? $this->created(self::write(...)) : "({$this->factory('\\' . $this->type->name())})()";
    }

    /**
     * Writes a closure that creates the object and calls the methods, so that this happens when the closure is called.
     *
     * @param string $type PHP type the closure returns.
     * @return string PHP expression.
     */
    public function factory(string $type): string
    {
        $calls = array_map(static fn (SetupCallData $call): string => "\$object->{$call->method}(" . implode(', ', array_map(self::write(...), $call->arguments)) . '); ', $this->calls);

        return $calls === []
            ? "static fn (): {$type} => {$this->code()}"
            : "static function (): {$type} { \$object = {$this->created(self::write(...))}; " . implode('', $calls) . 'return $object; }';
    }

    /**
     * Writes an argument.
     *
     * @param ValueInterface $value Argument.
     * @return string PHP expression.
     */
    private static function write(ValueInterface $value): string
    {
        return $value->code();
    }

    /**
     * Describes how the object is made, briefly; different ways have different descriptions.
     *
     * @return string Description such as `new \Order()->pay(3)`, which is no PHP expression where a method returns something else.
     */
    public function describe(): string
    {
        $describe = static fn (ValueInterface $value): string => $value instanceof self ? $value->describe() : $value->code();

        return $this->created($describe)
            . implode('', array_map(static fn (SetupCallData $call): string => "->{$call->method}(" . implode(', ', array_map($describe, $call->arguments)) . ')', $this->calls));
    }

    /**
     * Writes the call of the constructor.
     *
     * @param \Closure(ValueInterface): string $write Writes an argument.
     * @return string PHP expression, if the arguments are.
     */
    private function created(\Closure $write): string
    {
        return "new \\{$this->type->name()}(" . implode(', ', array_map($write, $this->arguments)) . ')';
    }
}
