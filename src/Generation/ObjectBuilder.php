<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Generation\Data\InputData;
use PHPVerify\Generation\Data\LiteralsData;
use PHPVerify\Generation\Data\MaterialData;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Exception\UnestablishedException;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Generation\Value\ArrayValue;
use PHPVerify\Generation\Value\ObjectValue;
use PHPVerify\Generation\Value\ScalarValue;
use PHPVerify\Generation\Value\ValueInterface;
use PHPVerify\Project\Data\VerifiedProjectData;
use PHPVerify\SourceVerifier;
use PHPVerify\Verification\Data\ExplorationData;
use PHPVerify\Verification\Data\ReturnPathData;
use PHPVerify\Verification\Data\ThrowPathData;
use PHPVerify\VerificationStatus;

/**
 * Constructs objects with their verified public constructors and establishes the state these leave.
 *
 * Objects are never given a state in any other way, so states only later method calls reach are not available.
 */
final readonly class ObjectBuilder
{
    private const string SYMBOL = 'g!state.';

    /**
     * @param SourceVerifier $verifier Explores verified constructors.
     * @param LiteralReader $literals Reads the literals of constructors.
     * @param InputGenerator $inputs Selects constructor arguments.
     * @param ValueEstablisher $values Establishes property values within the limits.
     * @param GenerationLimitsPolicy $limits Most objects per class and deepest nesting.
     */
    public function __construct(
        private SourceVerifier $verifier,
        private LiteralReader $literals,
        private InputGenerator $inputs,
        private ValueEstablisher $values,
        private GenerationLimitsPolicy $limits,
    ) {}

    /**
     * Constructs objects of all classes among types.
     *
     * @param list<TypeInterface> $types Parameter types.
     * @param LiteralsData $literals Literals of the function the objects are for, which constructor arguments are taken from too.
     * @param VerifiedProjectData $project Verified project.
     * @param int $depth Number of objects these are nested in.
     * @return MaterialData Literals with the constructed objects, and the reasons where there are none.
     */
    public function build(array $types, LiteralsData $literals, VerifiedProjectData $project, int $depth = 0): MaterialData
    {
        $objects = $obstacles = [];
        foreach (array_filter(array_map(ObjectType::of(...), $types)) as $type) {
            if (isset($objects[$type->key]) || isset($obstacles[$type->key])) {
                continue;
            }
            try {
                $objects[$type->key] = $this->objects($type, $literals, $project, $depth);
            } catch (UnsupportedException|UnestablishedException|GenerationLimitException $exception) {
                $obstacles[$type->key] = "No {$type->name()} object can be constructed: {$exception->getMessage()}";
            }
        }

        return new MaterialData($literals, $objects, $obstacles);
    }

    /**
     * Constructs objects of one class.
     *
     * @param ObjectType $type Class.
     * @param LiteralsData $literals Literals of the function the objects are for.
     * @param VerifiedProjectData $project Verified project.
     * @param int $depth Number of objects these are nested in.
     * @return non-empty-list<ObjectValue> Distinct objects.
     * @throws UnsupportedException When the constructor cannot be used.
     * @throws UnestablishedException When no arguments establish a complete state.
     * @throws GenerationLimitException When a limit is exceeded before an object was constructed.
     */
    private function objects(ObjectType $type, LiteralsData $literals, VerifiedProjectData $project, int $depth): array
    {
        if ($depth >= $this->limits->maxDepth()) {
            throw new UnsupportedException("objects are nested more than {$this->limits->maxDepth()} deep.");
        }
        $constructor = $type->model()->method('__construct');
        $declaration = $constructor === null ? null : $project->declaration($constructor);
        if ($declaration?->result->status !== VerificationStatus::Verified || !$declaration->function->isPublic()) {
            throw new UnsupportedException('the class has no verified public constructor.');
        }
        $exploration = $this->verifier->explore($declaration, $project);
        $merged = $literals->with($this->literals->read($declaration->function, $project->scope->classes()->enums()));
        $material = $this->build(array_values(array_map(static fn (ExpressionData $parameter): TypeInterface => $parameter->sort, $exploration->signature->parameters)), $merged, $project, $depth + 1);
        $objects = [];
        $failure = null;
        foreach ($this->inputs->generate($exploration, $material, $this->limits->maxObjects())->inputs as $input) {
            try {
                $objects[] = $this->construct($type, $exploration, $input);
            } catch (UnestablishedException|GenerationLimitException $exception) {
                $failure ??= $exception;
                if ($exception instanceof GenerationLimitException) {
                    break;
                }
            }
        }

        return $objects === [] ? throw $failure ?? new UnestablishedException('no constructor arguments were found.') : $objects;
    }

    /**
     * Establishes the state a constructor leaves for concrete arguments.
     *
     * A verified constructor initializes every property, so only the values are open.
     *
     * @param ObjectType $type Class.
     * @param ExplorationData $exploration Explored constructor.
     * @param InputData $input Arguments.
     * @return ObjectValue Object with the value of every property.
     * @throws UnestablishedException When the constructor does not accept the arguments, may throw or change one, or a property is not established.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function construct(ObjectType $type, ExplorationData $exploration, InputData $input): ObjectValue
    {
        $object = $exploration->constructed ?? throw new \LogicException('Not a constructor.');
        $called = SmtBuilder::and($exploration->precondition, $input->matches($exploration));
        $throws = SmtBuilder::or(...array_map(static fn (ThrowPathData $path): string => $path->point->path, $exploration->throws));
        if ($this->values->isPossible($exploration->symbols, SmtBuilder::and($called, $throws))) {
            throw new UnestablishedException('the constructor may throw.');
        }
        $returns = SmtBuilder::or(...array_map(static fn (ReturnPathData $path): string => $path->point->path, $exploration->returns));
        if (!$this->values->isPossible($exploration->symbols, SmtBuilder::and($called, $returns))) {
            throw new UnestablishedException('the constructor does not accept the arguments.');
        }
        $properties = $type->model()->properties;
        $terms = $symbols = $state = $held = [];
        foreach ($properties as $name => $property) {
            $terms[$name] = new ExpressionData($property->type, self::SYMBOL . $name);
            $symbols[self::SYMBOL . $name] = $property->type->smtSort();
        }
        $symbols = [...$exploration->symbols, ...$symbols];
        $left = $changed = [];
        $entry = $exploration->entry ?? throw new \LogicException('No heap.');
        foreach ($exploration->returns as $return) {
            $heap = $return->point->heap ?? throw new \LogicException('No heap.');
            $values = array_map(static fn (string $name): string => SmtBuilder::apply('=', $terms[$name]->term, $heap->read($properties[$name], $object->term)), array_keys($properties));
            $left[] = SmtBuilder::and($return->point->path, ...$values);
            $unchanged = [];
            foreach ($input->values as $name => $value) {
                if ($value instanceof ObjectValue) {
                    $parameter = $exploration->signature->parameters[$name];
                    array_push($unchanged, $value->equals($parameter, $heap), ...$this->sameReferences($value, $name, $parameter, $entry, $heap));
                }
            }
            $changed[] = SmtBuilder::and($return->point->path, SmtBuilder::not(SmtBuilder::and(...$unchanged)));
        }
        if ($this->values->isPossible($exploration->symbols, SmtBuilder::and($called, SmtBuilder::or(...$changed)))) {
            throw new UnestablishedException('the constructor may change an object it is given.');
        }
        $condition = SmtBuilder::and($called, SmtBuilder::or(...$left));
        foreach ($terms as $name => $term) {
            try {
                $value = ObjectType::of($term->sort) === null
                    ? $this->value($symbols, $condition, $term)
                    : $this->held($symbols, $condition, $term, $exploration, $input);
            } catch (UnestablishedException $exception) {
                throw new UnestablishedException("the value of property \${$name} is not established.", previous: $exception);
            }
            if (is_string($value)) {
                $held[$name] = $value;
            } else {
                $state[$name] = $value;
            }
        }

        return new ObjectValue($type, $input->values, $state, $held);
    }

    /**
     * Builds the conditions that an object still holds the very objects it held before, not only equal ones.
     *
     * @param ObjectValue $object Argument.
     * @param string $name Parameter name.
     * @param ExpressionData $parameter Symbolic parameter.
     * @param HeapData $before Object state at the call.
     * @param HeapData $after Object state after it.
     * @return list<string> Boolean SMT terms.
     */
    private function sameReferences(ObjectValue $object, string $name, ExpressionData $parameter, HeapData $before, HeapData $after): array
    {
        return array_map(
            static fn (array $old, array $new): string => SmtBuilder::apply('=', $old[2], $new[2]),
            $object->references($name, $parameter, $before),
            $object->references($name, $parameter, $after),
        );
    }

    /**
     * Establishes the value of a property that holds no object.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition State the constructor leaves.
     * @param ExpressionData $term Value of the property.
     * @return ValueInterface Value, with the next key of every array.
     * @throws UnestablishedException When it is not certain.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function value(array $symbols, string $condition, ExpressionData $term): ValueInterface
    {
        return $this->withNextKeys($symbols, $condition, $term, $this->values->establish($symbols, $condition, $term));
    }

    /**
     * Completes an established value with the next key of every array in it.
     *
     * Contracts and appends depend on these keys, which the elements do not tell: a state without them could satisfy
     * a precondition the real object violates.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition State the constructor leaves.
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
     * Establishes which argument a property holds.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition State the constructor leaves.
     * @param ExpressionData $term Value of the property.
     * @param ExplorationData $exploration Explored constructor.
     * @param InputData $input Arguments.
     * @return ValueInterface|string Null value, or the name of the argument.
     * @throws UnestablishedException When it certainly is neither null nor one of the arguments.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function held(array $symbols, string $condition, ExpressionData $term, ExplorationData $exploration, InputData $input): ValueInterface|string
    {
        if ($term->sort instanceof NullableType && !$this->values->isPossible($symbols, SmtBuilder::and($condition, SmtBuilder::not($term->sort->nullness($term->term))))) {
            return new ScalarValue(null);
        }
        foreach ($input->values as $name => $value) {
            $parameter = $exploration->signature->parameters[$name];
            if ($value instanceof ObjectValue && $value->type->equals(ObjectType::of($term->sort) ?? $term->sort)) {
                $isNull = $term->sort instanceof NullableType ? $term->sort->nullness($term->term) : SmtBuilder::false();
                $same = SmtBuilder::and(SmtBuilder::not($isNull), SmtBuilder::apply('=', self::reference($term), self::reference($parameter)));
                if (!$this->values->isPossible($symbols, SmtBuilder::and($condition, SmtBuilder::not($same)))) {
                    return $name;
                }
            }
        }

        throw new UnestablishedException('the property holds an object that is not an argument');
    }

    /**
     * Returns the reference of a value that is not null.
     *
     * @param ExpressionData $value Object or nullable object.
     * @return string SMT term.
     */
    private static function reference(ExpressionData $value): string
    {
        return $value->sort instanceof NullableType ? SmtBuilder::nonNull($value->term) : $value->term;
    }
}
