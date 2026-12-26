<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Call\ObjectCallResolverInterface;
use PHPVerify\Analysis\Compiler\EnumScope;
use PHPVerify\Analysis\Compiler\Rule\PropertyFetchRule;
use PHPVerify\Analysis\Data\CallExceptionData;
use PHPVerify\Analysis\Data\CallInstanceData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\FrameData;
use PHPVerify\Analysis\Data\FrameEntryData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\SymbolicSizeBudget;
use PHPVerify\Analysis\Heap\FrameResolver;
use PHPVerify\Analysis\Heap\HeapScope;
use PHPVerify\Analysis\Policy\FunctionCallPolicy;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\NullType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\ThrowableType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Type\VoidType;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Contract\Data\SignatureData;
use PHPVerify\Contract\Data\ThrowsClauseData;
use PHPVerify\Contract\SignatureReader;
use PHPVerify\Verification\Data\ExceptionalOutcomeData;
use PHPVerify\VerificationStatus;

/**
 * Abstracts each call of one function body by the contract of a callee verified in the same run.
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

    private bool $abstracted = false;

    /**
     * @param VerificationScope $scope Declarations and results of the source.
     * @param Stmt\Function_|Stmt\ClassMethod $caller Function whose body is analysed.
     * @param SignatureReader $signatures Reader of callee signatures and owner of symbol names.
     * @param ContractReader $contracts Reader of callee contracts.
     * @param IntegerSemanticsInterface $integers Program integer semantics defining the result domain.
     * @param \Closure(list<string>, array<string, ExpressionData>): ExpressionData $clauses Compiles the conjunction of contract expressions in a scope.
     * @param HeapScope $heaps Heap services the contracts read object state through.
     * @param \Closure(Expr): ExpressionData $constant Compiles a constant expression, such as a property default.
     * @param SymbolicSizeBudget $size Budget charged for what the calls add to object state.
     * @param EnumScope $enums Enums the caller may name.
     * @param FunctionCallPolicy $positional Policy deciding whether arguments bind by position.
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
        private readonly FrameResolver $frames = new FrameResolver(),
        private readonly ?InvariantChecker $invariants = null,
        private readonly SymbolicSizeBudget $size = new SymbolicSizeBudget(),
        private readonly EnumScope $enums = new EnumScope(),
        private readonly FunctionCallPolicy $positional = new FunctionCallPolicy(),
    ) {}

    /**
     * Builds the condition that every object in a list satisfies its class invariants in an object state.
     *
     * @param list<ExpressionData> $values Values of any type.
     * @param HeapData $heap Object state.
     * @param string $path Path condition.
     * @return string Boolean SMT term; true without an invariant checker.
     */
    private function invariantsOf(array $values, HeapData $heap, string $path): string
    {
        $checker = $this->invariants;

        return $checker === null ? SmtBuilder::true() : SmtBuilder::and(...array_map(static fn (ExpressionData $value): string => $checker->holds($value, $heap, $path), $values));
    }

    /** @inheritDoc */
    public function instantiateIn(Expr $call, array $arguments, SymbolicStateData $state): CallInstanceData
    {
        return $this->builtin($call, $arguments)
            ?? ($call instanceof Expr\New_ ? $this->construct($call, $arguments, $state) : $this->invoke($call, $arguments, $state));
    }

    /**
     * Calls a verified function or method on object state: the callee may change only its declared targets,
     * resolved with the identities of the arguments at the call, and objects it creates.
     *
     * @param Expr $call Function, static or instance method call.
     * @param list<ExpressionData> $arguments Evaluated operands: the receiver of an instance method call, then the arguments.
     * @param SymbolicStateData $state Caller state before the call.
     * @return CallInstanceData Precondition, result, contract, heap after the call and the caller's permission for its changes.
     * @throws UnsupportedException For unresolved callees, unverified contracts or mismatched arguments.
     */
    private function invoke(Expr $call, array $arguments, SymbolicStateData $state): CallInstanceData
    {
        $before = ($state->heap ?? throw new \LogicException('No heap.'))->asEntry();
        [$callee, $receiver, $arguments] = $call instanceof Expr\MethodCall ? $this->method($call, $arguments) : [$this->callee($call), null, $arguments];
        $name = $this->scope->result($callee)?->name ?? $callee->name->toString();
        $signature = $this->signatures->read($callee, $this->integers);
        $contracts = $this->contracts->read($callee);
        $scope = $this->parameters($signature, $arguments, $name);
        $bound = $receiver === null ? $scope : [...$scope, 'this' => PropertyFetchRule::reference($receiver)->withoutSafety()];
        $requires = $this->heaps->within($before, fn (): ExpressionData => ($this->clauses)($contracts->requires, $bound), $state->path);
        $frame = $this->frames->resolve($contracts->modifies, $bound, $before->next);
        [$after, $changed] = $this->observable($frame, $signature) ? $this->effects($frame, $before) : [$before, SmtBuilder::true()];
        $result = $this->result($signature);
        $ensures = $this->heaps->within($after, fn (): ExpressionData => ($this->clauses)($contracts->ensures, $signature->withResult($bound, $this->signatures->naming()->resultVariable(), $result)), $state->path);
        $present = $receiver === null || !$receiver->sort instanceof NullableType ? SmtBuilder::true() : SmtBuilder::not($receiver->sort->nullness($receiver->term));
        $passed = array_values($bound);

        return new CallInstanceData(
            SmtBuilder::and($present, $signature->refinement($scope), $requires->safe, $requires->term),
            $result,
            SmtBuilder::and($changed, $this->heaps->valueFacts($result, $after, $this->integers), $signature->returnRefinement($result->term), $ensures->safe, $ensures->term, $this->invariantsOf([...$passed, $result], $after, $state->path)),
            $this->exceptions($contracts->throws, $bound, $frame, $before, $state),
            $after->withEntry($state->heap),
            SmtBuilder::and(...array_map(fn (FrameEntryData $entry): string => $this->permits($entry), $frame->entries)),
            $this->invariantsOf($passed, $before, $state->path),
        );
    }

    /**
     * Lists the ways a call on object state may throw: each may have changed the declared targets, and the objects
     * the call received satisfy their class invariants. An object whose constructor throws is not among them.
     *
     * @param list<ThrowsClauseData> $throws Throws declarations of the callee.
     * @param array<string, ExpressionData> $scope Callee parameters, and `this` for instance methods.
     * @param FrameData $frame Callee frame resolved at the call.
     * @param HeapData $before Heap at the call, as the callee's entry state.
     * @param SymbolicStateData $state Caller state before the call.
     * @return list<CallExceptionData> Outcomes covering every permitted exception.
     * @throws UnsupportedException When a condition is unsupported.
     */
    private function exceptions(array $throws, array $scope, FrameData $frame, HeapData $before, SymbolicStateData $state): array
    {
        return array_map(function (ExceptionalOutcomeData $outcome) use ($scope, $frame, $before, $state): CallExceptionData {
            [$after, $changed] = $frame->entries === [] ? [$before, SmtBuilder::true()] : $this->effects($frame, $before);
            $ensures = $this->heaps->within($after, fn (): ExpressionData => ($this->clauses)($outcome->ensures, $scope), $state->path);

            return new CallExceptionData(
                $outcome->exception,
                SmtBuilder::and($changed, $ensures->safe, $ensures->term, $this->invariantsOf(array_values($scope), $after, $state->path)),
                $after->withEntry($state->heap ?? throw new \LogicException('No heap.')),
            );
        }, $this->outcomes($throws));
    }

    /**
     * Lists the exceptions a callee's Throws declarations permit.
     *
     * @param list<ThrowsClauseData> $throws Throws declarations of the callee.
     * @return list<ExceptionalOutcomeData> Exceptions with the conditions they imply.
     * @throws UnsupportedException When a declared class is not a supported exception.
     */
    private function outcomes(array $throws): array
    {
        return $throws === [] ? [] : (new ExceptionalContract($throws, $this->scope->classes()->throwables(), $this->clauses, $this->heaps))->outcomes();
    }

    /**
     * Resolves an instance method call through the receiver's class or enum, which is final, so the call is bound statically.
     *
     * @param Expr\MethodCall $call Instance method call.
     * @param list<ExpressionData> $operands Receiver, then the arguments.
     * @return array{Stmt\ClassMethod, ExpressionData, list<ExpressionData>} Verified method, receiver and arguments.
     * @throws UnsupportedException When the receiver is not an enum case or object of a supported class or the method is not accessible.
     */
    private function method(Expr\MethodCall $call, array $operands): array
    {
        $receiver = $operands[0] ?? throw new \LogicException('No receiver.');
        $name = $call->name instanceof Node\Identifier ? $call->name->toString() : '';
        $method = $this->scope->classes()->instanceMethod($receiver->sort, $name);
        $class = $method === null ? null : $this->scope->declarations()->classOf($method);
        if ($method === null || $class === null || !$this->scope->declarations()->accessible($method, $class, $this->caller)) {
            throw new UnsupportedException("Unsupported call to ->{$name}(): the receiver's class must declare an accessible instance method of that name.");
        }

        return [$this->verified($method, PropertyFetchRule::reference($receiver)->sort->name() . '::' . $name), $receiver, array_slice($operands, 1)];
    }

    /**
     * Tells whether a call can change object state its caller observes: a callee that may change no existing object
     * and returns no object or array can only create objects nothing reachable refers to.
     *
     * @param FrameData $frame Callee frame resolved at the call.
     * @param SignatureData $signature Callee signature.
     * @return bool True when the heap after the call must be modelled.
     */
    protected function observable(FrameData $frame, SignatureData $signature): bool
    {
        $returned = $signature->returnSort instanceof NullableType ? $signature->returnSort->inner : $signature->returnSort;

        return $frame->entries !== [] || ObjectType::of($returned) !== null || $returned instanceof ArrayType;
    }

    /**
     * Builds the heap after a call: every declared target may have changed, and the callee may have created objects.
     *
     * @param FrameData $frame Callee frame resolved at the call.
     * @param HeapData $before Heap at the call.
     * @return array{HeapData, string} Heap after the call, and what every execution guarantees about it.
     */
    private function effects(FrameData $frame, HeapData $before): array
    {
        $after = $before->withNext($this->fresh('Int'));
        $facts = [SmtBuilder::apply('>=', $after->next, $before->next)];
        foreach ($frame->entries as $entry) {
            foreach ($entry->properties() as $property) {
                $values = $after->values($property);
                $flags = $after->initialization($property);
                $this->size->reserve($values, $values, $flags, $flags, $flags, $entry->reference, $entry->present);
                $after = $after->withChanged($property, $entry->reference, $entry->present, $this->fresh($property->type->smtSort()), $this->fresh('Bool'));
            }
        }
        foreach ($frame->entries as $entry) {
            $facts[] = SmtBuilder::or(SmtBuilder::not($entry->present), $this->heaps->objectFacts(new ExpressionData($entry->type, $entry->reference), $after));
        }

        return [$after, SmtBuilder::and(...$facts)];
    }

    /**
     * Builds the condition that the caller may change what one callee target covers.
     *
     * @param FrameEntryData $entry Callee target.
     * @return string Boolean SMT term.
     */
    private function permits(FrameEntryData $entry): string
    {
        $covered = $entry->property === null ? [null] : [$entry->property];

        return SmtBuilder::or(SmtBuilder::not($entry->present), ...array_map(fn (?PropertyModelData $property): string => $this->heaps->allows($entry->reference, $property), $covered));
    }

    /** @inheritDoc */
    public function instantiate(Expr $call, array $arguments): CallInstanceData
    {
        $builtin = $this->builtin($call, $arguments);
        if ($builtin !== null) {
            return $builtin;
        }
        if ($call instanceof Expr\New_) {
            throw new UnsupportedException('Unsupported object creation: object state is not available.');
        }

        $callee = $this->callee($call);
        $signature = $this->signatures->read($callee, $this->integers);
        $contracts = $this->contracts->read($callee);
        $name = $this->scope->result($callee)?->name ?? $callee->name->toString();
        $this->assertNoObjects($signature, $name);
        $scope = $this->parameters($signature, $arguments, $name);
        $result = $this->result($signature);
        $requires = ($this->clauses)($contracts->requires, $scope);
        $ensures = ($this->clauses)($contracts->ensures, $signature->withResult($scope, $this->signatures->naming()->resultVariable(), $result));

        return new CallInstanceData(
            SmtBuilder::and($signature->refinement($scope), $requires->safe, $requires->term),
            $result,
            SmtBuilder::and($signature->returnSort->domain($result->term, $this->integers), $signature->returnRefinement($result->term), $ensures->safe, $ensures->term),
            array_map(function (ExceptionalOutcomeData $outcome) use ($scope): CallExceptionData {
                $condition = ($this->clauses)($outcome->ensures, $scope);

                return new CallExceptionData($outcome->exception, SmtBuilder::and($condition->safe, $condition->term));
            }, $this->outcomes($contracts->throws)),
        );
    }

    /**
     * Creates an object: allocates a fresh reference and applies the constructor's contract.
     *
     * @param Expr\New_ $call Object creation with a class name.
     * @param list<ExpressionData> $arguments Evaluated arguments.
     * @param SymbolicStateData $state Caller state before the creation.
     * @return CallInstanceData Constructor precondition, the new reference, its contract and the heap after construction.
     * @throws UnsupportedException For unsupported classes, inaccessible or unverified constructors, or mismatched arguments.
     */
    private function construct(Expr\New_ $call, array $arguments, SymbolicStateData $state): CallInstanceData
    {
        $heap = $state->heap ?? throw new UnsupportedException('Unsupported object creation: object state is not available.');
        $type = $this->scope->classes()->objectType($call->class instanceof Node\Name ? $call->class : throw new UnsupportedException('Unsupported object creation of a dynamic or anonymous class.'));
        $class = $type->model();
        $this->heaps->touch($class);
        $constructor = $class->method('__construct');
        if ($constructor !== null && !$this->scope->declarations()->accessible($constructor, $type->key, $this->caller)) {
            throw new UnsupportedException("Unsupported creation: {$class->name}::__construct() is " . ($constructor->isPrivate() ? 'private' : 'protected') . ' and not accessible here.');
        }

        return $constructor === null
            ? $this->defaultConstruct($type, $arguments, $heap)
            : $this->contractConstruct($type, $this->verified($constructor, $class->name . '::__construct'), $arguments, $state, $heap);
    }

    /**
     * Applies a call whose behaviour PHP defines exactly, without a contract.
     *
     * @param Expr $call Call node.
     * @param list<ExpressionData> $arguments Evaluated arguments.
     * @return CallInstanceData|null Exact call without effects on object state; null for calls of declared code.
     * @throws UnsupportedException For arguments PHP rejects or converts.
     */
    private function builtin(Expr $call, array $arguments): ?CallInstanceData
    {
        return $this->exception($call, $arguments) ?? $this->enumFrom($call, $arguments);
    }

    /**
     * Converts a backing value to its case, as `from()` of a backed enum does, throwing ValueError when there is none.
     *
     * @param Expr $call Call node.
     * @param list<ExpressionData> $arguments Evaluated arguments.
     * @return CallInstanceData|null Exact conversion; null for other calls.
     * @throws UnsupportedException For a value of another type or arguments that do not bind to the parameter.
     */
    private function enumFrom(Expr $call, array $arguments): ?CallInstanceData
    {
        $enum = $call instanceof Expr\StaticCall && $call->class instanceof Node\Name && $call->name instanceof Node\Identifier && $call->name->toLowerString() === 'from'
            ? $this->enums->named($call->class)
            : null;
        if (!$call instanceof Expr\StaticCall || $enum === null || $enum->model->backing === null) {
            return null;
        }
        if (count($arguments) !== 1 || !$this->positional->bindsByPosition($call)) {
            throw new UnsupportedException("Unsupported arguments of {$enum->name()}::from(): exactly one plain argument is supported.");
        }

        $throwables = $this->scope->classes()->throwables();
        $case = $enum->caseOf($arguments[0]);
        $missing = $case->sort->nullness($case->term);

        return new CallInstanceData(
            SmtBuilder::true(),
            new ExpressionData($enum, SmtBuilder::nonNull($case->term)),
            SmtBuilder::not($missing),
            [new CallExceptionData(ThrowableType::exactly(strtolower(\ValueError::class), $throwables), $missing)],
        );
    }

    /**
     * Creates an exception, whose standard constructor only stores its message, code and previous exception, which
     * are not modelled.
     *
     * @param Expr $call Call node.
     * @param list<ExpressionData> $arguments Evaluated arguments.
     * @return CallInstanceData|null Exact creation without effects on object state; null for other calls.
     * @throws UnsupportedException For unsupported exception classes or arguments PHP rejects or converts.
     */
    private function exception(Expr $call, array $arguments): ?CallInstanceData
    {
        $throwables = $this->scope->classes()->throwables();
        $name = $call instanceof Expr\New_ && $call->class instanceof Node\Name && $throwables->describes($call->class) ? $call->class : null;
        if ($name === null) {
            return null;
        }

        $class = $throwables->creatable($name);
        [$message, $code, $previous] = [...$arguments, null, null, null];
        $message?->requireSort(new ByteStringType());
        $code?->requireSort(SortEnum::Int);
        if (count($arguments) > 3 || !($previous === null || $previous->sort instanceof NullType || $previous->sort instanceof ThrowableType)) {
            throw new UnsupportedException("Unsupported arguments of {$name->toString()}: only a message, a code and a previous exception are supported.");
        }

        return new CallInstanceData(SmtBuilder::true(), ThrowableType::exactly($class, $throwables)->value(), SmtBuilder::true(), []);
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

        return new CallInstanceData(SmtBuilder::true(), new ExpressionData($type, $reference), $allocated, [], $after);
    }

    /**
     * Creates an object through its verified constructor, which leaves every property initialized and refined and
     * may change its declared targets like any other call.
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
        $before = $heap->asEntry();
        $requires = $this->heaps->within($before, fn (): ExpressionData => ($this->clauses)($contracts->requires, $scope), $state->path);
        $frame = $this->frames->resolve($contracts->modifies, $scope, $before->next);
        [$changed, $effects] = $frame->entries === [] ? [$before, SmtBuilder::true()] : $this->effects($frame, $before);
        [$reference, $after, $allocated] = $changed->allocate($type->model(), $this->fresh('Int'));
        $facts = [$effects, $allocated];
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
            SmtBuilder::and(...[...$facts, $ensures->safe, $ensures->term, $this->invariantsOf([...array_values($scope), $object], $after, $state->path)]),
            $this->exceptions($contracts->throws, $scope, $frame, $before, $state),
            $after->withEntry($heap),
            SmtBuilder::and(...array_map(fn (FrameEntryData $entry): string => $this->permits($entry), $frame->entries)),
            $this->invariantsOf(array_values($scope), $before, $state->path),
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
     * Introduces the result of a call, which its contract abstracts even when it has no value.
     *
     * @param SignatureData $signature Callee signature.
     * @return ExpressionData Fresh constant of the return type, or the void value.
     */
    private function result(SignatureData $signature): ExpressionData
    {
        $this->abstracted = true;

        return $signature->returnSort instanceof VoidType ? VoidType::value() : new ExpressionData($signature->returnSort, $this->fresh($signature->returnSort->smtSort()));
    }

    /**
     * Tells whether some call was replaced by its callee's contract, so that a violation is only a candidate.
     *
     * @return bool True once a call was abstracted.
     */
    public function hasAbstracted(): bool
    {
        return $this->abstracted || $this->symbols !== [];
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
     * Binds a callee's parameters to the arguments of a call, as PHP passes them: an omitted argument takes the
     * parameter's default, unless a later parameter requires one.
     *
     * @param SignatureData $signature Callee signature.
     * @param list<ExpressionData> $arguments Evaluated arguments.
     * @param string $name Callee name for messages.
     * @return array<string, ExpressionData> Parameter name mapped to its value.
     * @throws UnsupportedException When the arguments do not match the parameters.
     */
    private function parameters(SignatureData $signature, array $arguments, string $name): array
    {
        $names = array_keys($signature->parameters);
        $most = count($names);
        $least = 1 + max([-1, ...array_keys(array_diff($names, array_keys($signature->defaults)))]);
        if (count($arguments) < $least || count($arguments) > $most) {
            $expected = $least === $most ? "exactly {$most}" : "{$least} to {$most}";
            throw new UnsupportedException("Call to {$name}() must pass {$expected} " . ($most === 1 ? 'argument.' : 'arguments.'));
        }

        $scope = [];
        foreach ($names as $index => $parameter) {
            $scope[$parameter] = $this->argument($arguments[$index] ?? ($this->constant)($signature->defaults[$parameter]), $signature->parameters[$parameter]->sort, $name, $parameter);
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
            ?? throw new UnsupportedException('Unsupported call to ' . self::writtenName($call) . '(): the callee is not a function or static method certainly declared in the verified source.' . self::importHint($call));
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
            default => $this->depend($callee),
        };
    }

    /**
     * Records that the caller relies on a callee's verified contract, so that revoking it revokes the caller.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $callee Verified callee.
     * @return Stmt\Function_|Stmt\ClassMethod The callee.
     */
    private function depend(Stmt\Function_|Stmt\ClassMethod $callee): Stmt\Function_|Stmt\ClassMethod
    {
        $this->scope->depend($this->caller, $callee);

        return $callee;
    }

    /**
     * Suggests how to make an unqualified call certain, which may fall back to a global function.
     *
     * @param Expr $call Function or static method call.
     * @return string Hint preceded by a space, or an empty string.
     */
    private static function importHint(Expr $call): string
    {
        return $call instanceof Expr\FuncCall && $call->name instanceof Node\Name && $call->name->isUnqualified() && !$call->name->isFullyQualified()
            ? ' Import it with use function or write its fully qualified name if another file declares it.'
            : '';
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
