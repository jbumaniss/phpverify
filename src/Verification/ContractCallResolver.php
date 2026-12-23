<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Call\ObjectCallResolverInterface;
use PHPVerify\Analysis\Data\CallInstanceData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Heap\HeapScope;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Contract\Data\SignatureData;
use PHPVerify\Contract\SignatureReader;
use PHPVerify\VerificationStatus;

/**
 * Abstracts each call of one function body by the contract of a callee verified in the same source.
 *
 * The callee's preconditions, instantiated with the arguments, must be established by the caller. The
 * result is a fresh solver constant within the callee's return type, assumed to satisfy its postconditions.
 * A callee that is not verified, or whose verification is still in progress (recursion), is unsupported.
 *
 * Creating an object allocates a reference distinct from every existing object, then applies the verified
 * constructor's contract to an object whose properties are all initialized; a class without a constructor
 * starts from its property defaults.
 */
final class ContractCallResolver implements ObjectCallResolverInterface
{
    /** @var array<string, string> */
    private array $symbols = [];

    /**
     * @param VerificationScope $scope Declarations and results of the source.
     * @param Stmt\Function_|Stmt\ClassMethod $caller Function whose body is analysed.
     * @param SignatureReader $signatures Reader of callee signatures and owner of symbol names.
     * @param ContractReader $contracts Reader of callee contracts.
     * @param IntegerSemanticsInterface $integers Program integer semantics defining the result domain.
     * @param \Closure(list<string>, array<string, ExpressionData>): ExpressionData $clauses Compiles the conjunction of contract expressions in a scope.
     * @param HeapScope $heaps Heap services the contracts read object state through.
     * @param \Closure(Expr): ExpressionData $constant Compiles a constant expression, such as a property default.
     */
    public function __construct(
        private readonly VerificationScope $scope,
        private readonly Stmt\Function_|Stmt\ClassMethod $caller,
        private readonly SignatureReader $signatures,
        private readonly ContractReader $contracts,
        private readonly IntegerSemanticsInterface $integers,
        private readonly \Closure $clauses,
        private readonly HeapScope $heaps,
        private readonly \Closure $constant,
    ) {}

    /** @inheritDoc */
    public function instantiateIn(Expr $call, array $arguments, SymbolicStateData $state): CallInstanceData
    {
        return $call instanceof Expr\New_ ? $this->construct($call, $arguments, $state) : $this->instantiate($call, $arguments);
    }

    /** @inheritDoc */
    public function instantiate(Expr $call, array $arguments): CallInstanceData
    {
        if ($call instanceof Expr\New_) {
            throw new UnsupportedException('Unsupported object creation: object state is not available.');
        }

        $callee = $this->callee($call);
        $signature = $this->signatures->read($callee, $this->integers);
        $contracts = $this->contracts->read($callee);
        $name = $this->scope->result($callee)?->name ?? $callee->name->toString();
        $this->assertNoObjects($signature, $name);
        $scope = $this->parameters($signature, $arguments, $name);
        $symbol = $this->signatures->naming()->callResultSymbol(count($this->symbols) + 1);
        $this->symbols[$symbol] = $signature->returnSort->smtSort();
        $result = new ExpressionData($signature->returnSort, $symbol);
        $requires = ($this->clauses)($contracts->requires, $scope);
        $ensures = ($this->clauses)($contracts->ensures, [...$scope, $this->signatures->naming()->resultVariable() => $result]);

        return new CallInstanceData(
            SmtBuilder::and($signature->refinement($scope), $requires->safe, $requires->term),
            $result,
            SmtBuilder::and($signature->returnSort->domain($symbol, $this->integers), $signature->returnRefinement($symbol), $ensures->safe, $ensures->term),
        );
    }

    /**
     * Creates an object: allocates a fresh reference and applies the constructor's contract.
     *
     * @param Expr\New_ $call Object creation with a class name.
     * @param list<ExpressionData> $arguments Evaluated arguments.
     * @param SymbolicStateData $state Caller state before the creation.
     * @return CallInstanceData Constructor precondition, the new reference, its contract and the heap after construction.
     * @throws UnsupportedException For unsupported classes, unverified constructors or mismatched arguments.
     */
    private function construct(Expr\New_ $call, array $arguments, SymbolicStateData $state): CallInstanceData
    {
        $heap = $state->heap ?? throw new UnsupportedException('Unsupported object creation: object state is not available.');
        $type = $this->scope->classes()->objectType($call->class instanceof Node\Name ? $call->class : throw new UnsupportedException('Unsupported object creation of a dynamic or anonymous class.'));
        $class = $type->model();
        $this->heaps->touch($class);
        $constructor = $class->method('__construct');

        return $constructor === null
            ? $this->defaultConstruct($type, $arguments, $heap)
            : $this->contractConstruct($type, $this->verified($constructor, $class->name . '::__construct'), $arguments, $state, $heap);
    }

    /**
     * Creates an object of a class without a constructor: its properties start from their defaults, the others uninitialized.
     *
     * @param ObjectType $type Type of the object.
     * @param list<ExpressionData> $arguments Evaluated arguments, which must be none.
     * @param HeapData $heap Heap before the creation.
     * @return CallInstanceData Exact creation.
     * @throws UnsupportedException When arguments are passed or a default is not a supported constant.
     */
    private function defaultConstruct(ObjectType $type, array $arguments, HeapData $heap): CallInstanceData
    {
        if ($arguments !== []) {
            throw new UnsupportedException("Call to {$type->name()}::__construct() must pass no arguments.");
        }

        [$reference, $after, $allocated] = $heap->allocate($type->model());
        foreach ($type->model()->properties as $property) {
            $after = $property->default === null
                ? $after->withInitialized($property, $reference, false)
                : $after->withStored($property, $reference, $this->defaultValue($property));
        }

        return new CallInstanceData(SmtBuilder::true(), new ExpressionData($type, $reference), $allocated, $after);
    }

    /**
     * Creates an object through its verified constructor, which leaves every property initialized and refined.
     *
     * @param ObjectType $type Type of the object.
     * @param Stmt\ClassMethod $constructor Verified constructor.
     * @param list<ExpressionData> $arguments Evaluated arguments.
     * @param SymbolicStateData $state Caller state before the creation.
     * @param HeapData $heap Heap before the creation.
     * @return CallInstanceData Constructor precondition, new reference, contract and heap after construction.
     * @throws UnsupportedException For mismatched arguments or unsupported contracts.
     */
    private function contractConstruct(ObjectType $type, Stmt\ClassMethod $constructor, array $arguments, SymbolicStateData $state, HeapData $heap): CallInstanceData
    {
        $name = $type->name() . '::__construct';
        $signature = $this->signatures->read($constructor, $this->integers);
        $contracts = $this->contracts->read($constructor);
        $scope = $this->parameters($signature, $arguments, $name);
        $requires = $this->heaps->within($heap, fn (): ExpressionData => ($this->clauses)($contracts->requires, $scope), $state->path);
        [$reference, $after, $allocated] = $heap->allocate($type->model(), $this->fresh('Int'));
        $facts = [$allocated];
        foreach ($type->model()->properties as $property) {
            $value = new ExpressionData($property->type, $this->fresh($property->type->smtSort()));
            $after = $after->withStored($property, $reference, $value->term);
            $facts[] = SmtBuilder::and($this->heaps->valueFacts($value, $after, $this->integers), $property->refinement($value->term));
        }

        $object = new ExpressionData($type, $reference);
        $ensures = $this->heaps->within($after, fn (): ExpressionData => ($this->clauses)($contracts->ensures, [...$scope, 'this' => $object]), $state->path);

        return new CallInstanceData(
            SmtBuilder::and($signature->refinement($scope), $requires->safe, $requires->term),
            $object,
            SmtBuilder::and(...[...$facts, $ensures->safe, $ensures->term]),
            $after,
        );
    }

    /**
     * Compiles the default of a property, which PHP evaluates as a constant expression.
     *
     * @param PropertyModelData $property Property with a default.
     * @return string SMT term of the default, of the property's type.
     * @throws UnsupportedException When the default is not a supported, safe constant of the property's type.
     */
    private function defaultValue(PropertyModelData $property): string
    {
        $value = ($this->constant)($property->default ?? throw new \LogicException('No default.'))->convertTo($property->type);

        return $value->isSafe() ? $value->term : throw new UnsupportedException("Unsupported default of {$property->slot()}.");
    }

    /**
     * Introduces a fresh constant of a call's effect, counted with the call results as an abstraction.
     *
     * @param string $sort SMT sort.
     * @return string Constant name.
     */
    private function fresh(string $sort): string
    {
        $symbol = $this->signatures->naming()->callResultSymbol(count($this->symbols) + 1);
        $this->symbols[$symbol] = $sort;

        return $symbol;
    }

    /**
     * Binds a callee's parameters to the arguments of a call, as PHP passes them.
     *
     * @param SignatureData $signature Callee signature.
     * @param list<ExpressionData> $arguments Evaluated arguments.
     * @param string $name Callee name for messages.
     * @return array<string, ExpressionData> Parameter name mapped to its value.
     * @throws UnsupportedException When the arguments do not match the parameters.
     */
    private function parameters(SignatureData $signature, array $arguments, string $name): array
    {
        if (count($arguments) !== count($signature->parameters)) {
            $expected = count($signature->parameters);
            throw new UnsupportedException("Call to {$name}() must pass exactly {$expected} " . ($expected === 1 ? 'argument.' : 'arguments.'));
        }

        $scope = [];
        foreach (array_keys($signature->parameters) as $index => $parameter) {
            $scope[$parameter] = $this->argument($arguments[$index], $signature->parameters[$parameter]->sort, $name, $parameter);
        }

        return $scope;
    }

    /**
     * Converts an argument to its parameter's declared type, as PHP passes it.
     *
     * @param ExpressionData $argument Argument value.
     * @param TypeInterface $type Declared parameter type.
     * @param string $callee Callee name for messages.
     * @param string $parameter Parameter name for messages.
     * @return ExpressionData Argument of the parameter type.
     * @throws UnsupportedException When the parameter type does not accept the argument.
     */
    private function argument(ExpressionData $argument, TypeInterface $type, string $callee, string $parameter): ExpressionData
    {
        try {
            return $argument->convertTo($type);
        } catch (UnsupportedException) {
            throw new UnsupportedException("Call to {$callee}() passes a value of another type to \${$parameter}.");
        }
    }

    /**
     * Rejects callees that receive or return object references, whose effects on object state calls do not model yet.
     *
     * @param SignatureData $signature Callee signature.
     * @param string $name Callee name for the message.
     * @throws UnsupportedException When a parameter or the result is an object reference.
     */
    protected function assertNoObjects(SignatureData $signature, string $name): void
    {
        $types = [$signature->returnSort, ...array_map(static fn (ExpressionData $parameter): TypeInterface => $parameter->sort, array_values($signature->parameters))];
        foreach ($types as $type) {
            if (ObjectType::of($type) !== null) {
                throw new UnsupportedException("Unsupported call to {$name}(): calls passing or returning objects are not supported.");
            }
        }
    }

    /**
     * Returns the solver constants introduced for call results so far.
     *
     * @return array<string, string> Constant name mapped to its SMT sort.
     */
    public function symbols(): array
    {
        return $this->symbols;
    }

    /**
     * Returns the verified declaration a call invokes.
     *
     * @param Expr $call Function or static method call.
     * @return Stmt\Function_|Stmt\ClassMethod Callee whose contract has been verified.
     * @throws UnsupportedException When the callee is unknown, has no contract, is not verified or is still being verified.
     */
    private function callee(Expr $call): Stmt\Function_|Stmt\ClassMethod
    {
        $callee = $this->scope->declarations()->resolve($call, $this->caller)
            ?? throw new UnsupportedException('Unsupported call to ' . self::writtenName($call) . '(): the callee is not a function or static method certainly declared in the verified source.');
        return $this->verified($callee, $callee->name->toString());
    }

    /**
     * Requires a callee to have a verified contract.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $callee Callee declaration.
     * @param string $name Callee name for messages.
     * @return Stmt\Function_|Stmt\ClassMethod The callee.
     * @throws UnsupportedException When the callee has no contract, is not verified or is still being verified.
     */
    private function verified(Stmt\Function_|Stmt\ClassMethod $callee, string $name): Stmt\Function_|Stmt\ClassMethod
    {
        $result = $this->scope->result($callee);

        return match (true) {
            !$this->contracts->hasContract($callee) => throw new UnsupportedException("Call to {$name}() cannot be verified: {$name} has no contract."),
            $result === null => throw new UnsupportedException("Call to {$name}() cannot be verified: {$name} is recursive or not yet verified."),
            $result->status !== VerificationStatus::Verified => throw new UnsupportedException("Call to {$name}() relies on a contract that is not verified: {$name} is {$result->status->value}."),
            default => $callee,
        };
    }

    /**
     * Describes the callee of a call as written in the source.
     *
     * @param Expr $call Function or static method call.
     * @return string Name, Class::method, or the node type for dynamic callees.
     */
    private static function writtenName(Expr $call): string
    {
        return match (true) {
            $call instanceof Expr\FuncCall && $call->name instanceof Node\Name => $call->name->toString(),
            $call instanceof Expr\StaticCall && $call->class instanceof Node\Name && $call->name instanceof Node\Identifier => $call->class->toString() . '::' . $call->name->toString(),
            default => $call->getType(),
        };
    }
}
