<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Generation\Data\InputData;
use PHPVerify\Generation\Data\ObjectStateData;
use PHPVerify\Generation\Data\SetupCallData;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Exception\UnestablishedException;
use PHPVerify\Generation\Value\ArrayValue;
use PHPVerify\Generation\Value\ObjectValue;
use PHPVerify\Generation\Value\ScalarValue;
use PHPVerify\Generation\Value\ValueInterface;
use PHPVerify\Verification\Data\ExplorationData;
use PHPVerify\Verification\Data\ReturnPathData;
use PHPVerify\Verification\Data\ThrowPathData;

/**
 * Establishes the state in which a verified constructor or method certainly leaves an object for concrete arguments.
 *
 * Every object reachable afterwards is one that existed at the call, whose identity is kept, or the constructed one.
 */
final readonly class StateEstablisher
{
    private const string SYMBOL = 'g!state.';

    /**
     * @param ValueEstablisher $values Establishes property values within the limits.
     */
    public function __construct(private ValueEstablisher $values) {}

    /**
     * Establishes the object a constructor creates.
     *
     * @param ExplorationData $exploration Explored constructor.
     * @param InputData $input Arguments.
     * @return ObjectValue Object with its complete state.
     * @throws UnestablishedException When the call is not certain to return or its effect is not established.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    public function construct(ExplorationData $exploration, InputData $input): ObjectValue
    {
        $object = $exploration->constructed ?? throw new \LogicException('Not a constructor.');

        return new ObjectValue($input->values, $this->reachable($exploration, $input, 'constructor', $object, null));
    }

    /**
     * Establishes the state of an object after calling a method on it.
     *
     * @param ExplorationData $exploration Explored method.
     * @param string $method Name of the method.
     * @param InputData $input Arguments, among them the object as `this`.
     * @return ObjectValue The same object after the call.
     * @throws UnestablishedException When the call is not certain to return or its effect is not established.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    public function call(ExplorationData $exploration, string $method, InputData $input): ObjectValue
    {
        $receiver = $input->values['this'] ?? null;
        if (!$receiver instanceof ObjectValue) {
            throw new \LogicException('Not a method of an object.');
        }
        $call = new SetupCallData($method, array_diff_key($input->values, ['this' => true]));

        return new ObjectValue($receiver->arguments, $this->reachable($exploration, $input, 'method', $exploration->signature->parameters['this'], 'this'), [...$receiver->calls, $call]);
    }

    /**
     * Establishes the states of an object and of all objects reachable from it after a call.
     *
     * @param ExplorationData $exploration Explored constructor or method.
     * @param InputData $input Arguments.
     * @param string $kind What is called, for messages.
     * @param ExpressionData $root Object.
     * @param string|null $parameter Parameter naming the object, or null for a constructed one.
     * @return non-empty-list<ObjectStateData> States, that of the object first.
     * @throws UnestablishedException When the call is not certain to return or its effect is not established.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function reachable(ExplorationData $exploration, InputData $input, string $kind, ExpressionData $root, ?string $parameter): array
    {
        $called = SmtBuilder::and($exploration->precondition, $input->matches($exploration));
        $this->requireReturn($exploration, $called, $kind);
        [$known, $positions] = $this->existing($exploration, $input);
        $pending = [[$root->term, ObjectType::of($root->sort) ?? throw new \LogicException('Not an object.'), $parameter === null ? null : $positions[$parameter]]];
        $numbers = $parameter === null ? [] : [$positions[$parameter] => 0];
        $states = [];
        for ($index = 0; $index < count($pending); ++$index) {
            [$reference, $type, $position] = $pending[$index];
            $before = $position === null ? null : $known[$position][1];
            $values = $held = [];
            foreach ($this->after($exploration, $called, $reference, $type, $before, $known) as $name => $outcome) {
                if ($outcome instanceof ValueInterface) {
                    $values[$name] = $outcome;
                    continue;
                }
                if (!isset($numbers[$outcome])) {
                    $numbers[$outcome] = count($pending);
                    $pending[] = [$known[$outcome][0], $known[$outcome][1]->type, $outcome];
                }
                $held[$name] = $numbers[$outcome];
            }
            $states[] = new ObjectStateData($type, $values, $held);
        }

        return $states;
    }

    /**
     * Requires that a call satisfies the preconditions and certainly returns.
     *
     * @param ExplorationData $exploration Explored constructor or method.
     * @param string $called Condition of the call.
     * @param string $kind What is called, for messages.
     * @throws UnestablishedException When it is not certain.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function requireReturn(ExplorationData $exploration, string $called, string $kind): void
    {
        $returns = SmtBuilder::or(...array_map(static fn (ReturnPathData $path): string => $path->point->path, $exploration->returns));
        $throws = SmtBuilder::or(...array_map(static fn (ThrowPathData $path): string => $path->point->path, $exploration->throws));
        if ($this->values->isPossible($exploration->symbols, SmtBuilder::and($called, $throws))) {
            throw new UnestablishedException("the {$kind} may throw.");
        }
        if (!$this->values->isPossible($exploration->symbols, SmtBuilder::and($called, $returns))) {
            throw new UnestablishedException("the {$kind} does not accept the arguments.");
        }
    }

    /**
     * Lists the objects that exist at a call.
     *
     * @param ExplorationData $exploration Explored constructor or method.
     * @param InputData $input Arguments.
     * @return array{list<array{string, ObjectStateData}>, array<string, int>} Reference and state of each object, whose held positions are those of this list, and the position of each argument that is an object.
     */
    private function existing(ExplorationData $exploration, InputData $input): array
    {
        $known = $positions = [];
        foreach ($input->values as $name => $value) {
            if (!$value instanceof ObjectValue) {
                continue;
            }
            $positions[$name] = $offset = count($known);
            $references = $value->references($exploration->signature->parameters[$name], $exploration->entry ?? throw new \LogicException('No heap.'));
            foreach ($value->objects as $position => $object) {
                $known[] = [$references[$position], new ObjectStateData($object->type, $object->values, array_map(static fn (int $held): int => $offset + $held, $object->held))];
            }
        }

        return [$known, $positions];
    }

    /**
     * Establishes the properties of one object after a call.
     *
     * @param ExplorationData $exploration Explored constructor or method.
     * @param string $called Condition of the call.
     * @param string $reference SMT term of the object's reference.
     * @param ObjectType $type Class.
     * @param ObjectStateData|null $before State at the call; null for a constructed object, whose properties its verified constructor initializes.
     * @param list<array{string, ObjectStateData}> $known Objects that exist at the call.
     * @return array<string, ValueInterface|int> Value, or position of the held object among the known ones, by property name.
     * @throws UnestablishedException When a property is not established.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function after(ExplorationData $exploration, string $called, string $reference, ObjectType $type, ?ObjectStateData $before, array $known): array
    {
        $properties = $type->model()->properties;
        $entry = $exploration->entry ?? throw new \LogicException('No heap.');
        $open = array_filter($properties, static fn (PropertyModelData $property): bool => $before === null || array_filter($exploration->returns, static fn (ReturnPathData $path): bool => !self::keeps($property, $entry, $path->point->heap)) !== []);
        $symbols = $exploration->symbols;
        $terms = $left = $uninitialized = [];
        foreach ($open as $name => $property) {
            $terms[$name] = new ExpressionData($property->type, self::SYMBOL . $name);
            $symbols[self::SYMBOL . $name] = $property->type->smtSort();
        }
        foreach ($exploration->returns as $path) {
            $heap = $path->point->heap ?? throw new \LogicException('No heap.');
            $left[] = SmtBuilder::and($path->point->path, ...array_map(static fn (string $name): string => SmtBuilder::apply('=', $terms[$name]->term, $heap->read($open[$name], $reference)), array_keys($open)));
            $uninitialized[] = SmtBuilder::and($path->point->path, SmtBuilder::not(SmtBuilder::and(...array_map(static fn (PropertyModelData $property): string => $heap->isInitialized($property, $reference), array_values($open)))));
        }
        if ($before !== null && $open !== [] && $this->values->isPossible($exploration->symbols, SmtBuilder::and($called, SmtBuilder::or(...$uninitialized)))) {
            throw new UnestablishedException('a property may be unset.');
        }
        $condition = SmtBuilder::and($called, SmtBuilder::or(...$left));
        $outcomes = [];
        foreach (array_keys($properties) as $name) {
            $previous = $before === null ? null : $before->values[$name] ?? $before->held[$name];
            try {
                $outcomes[$name] = match (true) {
                    !isset($terms[$name]) => $previous ?? throw new \LogicException('No previous state.'),
                    ObjectType::of($terms[$name]->sort) === null => $this->value($symbols, $condition, $terms[$name], $previous instanceof ValueInterface ? $previous : null),
                    default => $this->held($symbols, $condition, $terms[$name], $known, is_int($previous) ? $previous : null),
                };
            } catch (UnestablishedException $exception) {
                throw new UnestablishedException("the value of property \${$name} is not established.", previous: $exception);
            }
        }

        return $outcomes;
    }

    /**
     * Tells whether a property certainly was not written on a path.
     *
     * @param PropertyModelData $property Property.
     * @param HeapData $before Object state at the call.
     * @param HeapData|null $after Object state after it.
     * @return bool False when it may have been.
     */
    private static function keeps(PropertyModelData $property, HeapData $before, ?HeapData $after): bool
    {
        return $after !== null && $after->values($property) === $before->values($property) && $after->initialization($property) === $before->initialization($property);
    }

    /**
     * Establishes the value of a property that holds no object.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition State the call leaves.
     * @param ExpressionData $term Value of the property.
     * @param ValueInterface|null $previous Value at the call, which is tried first.
     * @return ValueInterface Value, with the next key of every array.
     * @throws UnestablishedException When it is not certain.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function value(array $symbols, string $condition, ExpressionData $term, ?ValueInterface $previous): ValueInterface
    {
        if ($previous !== null && !$this->values->isPossible($symbols, SmtBuilder::and($condition, SmtBuilder::not($previous->equals($term))))) {
            return $previous;
        }

        return $this->withNextKeys($symbols, $condition, $term, $this->values->establish($symbols, $condition, $term));
    }

    /**
     * Completes an established value with the next key of every array in it.
     *
     * Contracts and appends depend on these keys, which the elements do not tell: a state without them could satisfy
     * a precondition the real object violates.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition State the call leaves.
     * @param ExpressionData $term Term having the value.
     * @param ValueInterface $value Established value.
     * @return ValueInterface Complete value.
     * @throws UnestablishedException When a next key is not certain.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function withNextKeys(array $symbols, string $condition, ExpressionData $term, ValueInterface $value): ValueInterface
    {
        if (!$value instanceof ArrayValue) {
            return $value;
        }
        $array = $term->sort instanceof NullableType ? $term->sort->withoutNull($term) : $term;
        $type = $array->sort instanceof ArrayType ? $array->sort : throw new \LogicException('Not an array.');
        $next = $this->values->establish($symbols, $condition, new ExpressionData(SortEnum::Int, PhpArraySmt::next($array->term)));
        $elements = [];
        foreach (array_keys($value->elements) as $position => $key) {
            $elements[$key] = $this->withNextKeys($symbols, $condition, new ExpressionData($type->value, PhpArraySmt::valueAt($array->term, (string) $position)), $value->elements[$key]);
        }

        return new ArrayValue($elements, $next instanceof ScalarValue && is_int($next->value) ? $next->value : throw new \LogicException('Not a key.'));
    }

    /**
     * Establishes which object a property holds.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition State the call leaves.
     * @param ExpressionData $term Value of the property.
     * @param list<array{string, ObjectStateData}> $known Objects that exist at the call.
     * @param int|null $previous Position of the object held at the call, which is tried first.
     * @return ValueInterface|int Null value, or the position of the object.
     * @throws UnestablishedException When it certainly is neither null nor one of these objects.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function held(array $symbols, string $condition, ExpressionData $term, array $known, ?int $previous): ValueInterface|int
    {
        if ($term->sort instanceof NullableType && !$this->values->isPossible($symbols, SmtBuilder::and($condition, ObjectValue::isPresent($term)))) {
            return new ScalarValue(null);
        }
        foreach (array_unique([...($previous === null ? [] : [$previous]), ...array_keys($known)]) as $position) {
            [$reference, $object] = $known[$position];
            if ($object->type->equals(ObjectType::of($term->sort) ?? $term->sort)) {
                $same = SmtBuilder::and(ObjectValue::isPresent($term), SmtBuilder::apply('=', ObjectValue::reference($term), $reference));
                if (!$this->values->isPossible($symbols, SmtBuilder::and($condition, SmtBuilder::not($same)))) {
                    return $position;
                }
            }
        }

        throw new UnestablishedException('the property holds an object that did not exist at the call');
    }
}
