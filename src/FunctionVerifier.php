<?php

declare(strict_types=1);

namespace PHPVerify;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\Parser;
use PHPVerify\Analysis\Compiler\ContractExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExecutionResultData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Data\ReturnPointData;
use PHPVerify\Analysis\Data\ThrowPointData;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionEngine;
use PHPVerify\Analysis\Heap\ClassTrustInterface;
use PHPVerify\Analysis\Heap\FrameResolver;
use PHPVerify\Analysis\Heap\HeapScope;
use PHPVerify\Analysis\Semantics\MathematicalIntegerSemantics;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Type\VoidType;
use PHPVerify\Contract\ClassRegistry;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Contract\LoopContractReader;
use PHPVerify\Contract\Data\ContractsData;
use PHPVerify\Contract\Data\SignatureData;
use PHPVerify\Contract\PhpDoc\PhpDocVariableTypes;
use PHPVerify\Contract\SignatureReader;
use PHPVerify\Contract\ThrowableRegistry;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\SolverResult;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\Verification\ContractCallResolver;
use PHPVerify\Verification\ContractCompatibility;
use PHPVerify\Verification\ContractLoopResolver;
use PHPVerify\Verification\Data\ConstructionData;
use PHPVerify\Verification\Data\ExplorationData;
use PHPVerify\Verification\Data\ObligationViolationData;
use PHPVerify\Verification\Data\ReturnPathData;
use PHPVerify\Verification\Data\ThrowPathData;
use PHPVerify\Verification\DeclarationRegistry;
use PHPVerify\Verification\ExceptionalContract;
use PHPVerify\Verification\InvariantChecker;
use PHPVerify\Verification\ObligationChecker;
use PHPVerify\Verification\ScopeClassTrust;
use PHPVerify\Verification\VerificationScope;

/**
 * Verifies one annotated function against its contracts; every collaborator is replaceable.
 */
readonly class FunctionVerifier
{
    private SignatureReader $signatures;
    private ContractReader $contracts;
    private ExecutionEngine $engine;
    private ExpressionCompiler $contractCompiler;
    private ObligationChecker $obligations;

    /**
     * @param Parser $parser Parser for contract expressions.
     * @param Solver $solver Decides verification conditions.
     * @param SignatureReader|null $signatures Signature reader; null uses the default.
     * @param ContractReader|null $contracts Contract reader; null reads Requires/Ensures with $parser.
     * @param ExecutionEngine|null $engine Symbolic executor; null uses the default.
     * @param ExpressionCompiler|null $contractCompiler Contract compiler; null uses mathematical integers.
     * @param ObligationChecker|null $obligations Obligation checker; null uses $solver.
     */
    public function __construct(
        private Parser $parser,
        private Solver $solver,
        ?SignatureReader $signatures = null,
        ?ContractReader $contracts = null,
        ?ExecutionEngine $engine = null,
        ?ExpressionCompiler $contractCompiler = null,
        ?ObligationChecker $obligations = null,
    ) {
        $this->signatures = $signatures ?? new SignatureReader();
        $this->contracts = $contracts ?? new ContractReader($parser);
        $this->engine = $engine ?? new ExecutionEngine(variableTypes: new PhpDocVariableTypes());
        $this->contractCompiler = $contractCompiler ?? new ContractExpressionCompiler(
            new MathematicalIntegerSemantics(),
            limits: $this->engine->limits(),
            functions: $this->engine->functions(),
            builtins: $this->engine->builtins(),
            heaps: $this->engine->heaps(),
            enums: $this->engine->enums(),
        );
        $this->obligations = $obligations ?? new ObligationChecker($solver);
    }

    /**
     * Tells whether the function declares a contract.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @return bool True when the function should be verified.
     */
    public function hasContract(Stmt\Function_|Stmt\ClassMethod $function): bool
    {
        return $this->contracts->hasContract($function);
    }

    /**
     * Creates the scope in which declarations analysed together may call each other.
     *
     * @param list<Node> $nodes Name-resolved top-level nodes of the analysed source, of one file or several.
     * @return VerificationScope Scope without results, resolving calls with the engine's function call policy.
     */
    public function scope(array $nodes): VerificationScope
    {
        return new VerificationScope(new DeclarationRegistry($nodes, $this->engine->functions()), $this->classes($nodes));
    }

    /**
     * Creates the registry of the classes declared in the analysed source; override to admit or reject class features.
     *
     * @param list<Node> $nodes Name-resolved top-level nodes of the analysed source, of one file or several.
     * @return ClassRegistry Registry mapping property types with the signature reader's type mapper.
     */
    protected function classes(array $nodes): ClassRegistry
    {
        return new ClassRegistry($nodes, $this->signatures->types(), contracts: $this->contracts);
    }

    /**
     * Verifies the function, reporting unsupported input as unknown.
     *
     * Calls are supported only with a scope, and only of callees whose verified result the scope records.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Annotated function declaration.
     * @param VerificationScope|null $scope Source declarations and verified callees; null makes calls of functions and static methods unknown.
     * @return VerificationResult Verification outcome.
     */
    public function verify(Stmt\Function_|Stmt\ClassMethod $function, ?VerificationScope $scope = null): VerificationResult
    {
        if ($function instanceof Stmt\ClassMethod && $function->stmts === null) {
            return $this->result($function, VerificationStatus::Unknown, 'Abstract method: its contract is not verified on its own; each implementation in the analysed source is checked against it.');
        }

        try {
            return $this->verifySupported($function, $scope);
        } catch (UnsupportedException | Error $exception) {
            return $this->result($function, VerificationStatus::Unknown, $exception->getMessage(), causeLine: $exception instanceof UnsupportedException ? $exception->sourceLine() : null);
        }
    }

    /**
     * Runs the verification pipeline on a function assumed to be supported.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Annotated function declaration.
     * @param VerificationScope|null $scope Source declarations and verified callees, or null.
     * @return VerificationResult Verification outcome.
     * @throws UnsupportedException When any stage leaves the supported subset.
     */
    protected function verifySupported(Stmt\Function_|Stmt\ClassMethod $function, ?VerificationScope $scope = null): VerificationResult
    {
        $exploration = $this->explored($function, $scope, false);
        $violation = $this->obligations->firstViolation($exploration->symbols, $exploration->precondition, $exploration->obligations);

        if ($violation !== null) {
            return $this->violationResult($function, $violation);
        }

        $postconditions = SmtBuilder::or($this->violations($exploration->returns), $this->violations($exploration->throws));
        $outcome = $this->outcome($function, $this->solver->check($exploration->symbols, SmtBuilder::and($exploration->precondition, $postconditions)), $exploration->abstractions);
        $scope?->rely($function, array_merge(...array_map(static fn (HeapScope $heaps): array => $heaps->relied(), $this->heapScopes())));

        return $outcome;
    }

    /**
     * Explores the symbolic paths of a function without deciding whether its contract holds on them.
     *
     * Conclusions about executions may be drawn from the paths only for a declaration the scope records as verified.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Annotated function declaration.
     * @param VerificationScope|null $scope Source declarations and verified callees, or null.
     * @return ExplorationData Paths with the results the contract admits on them.
     * @throws UnsupportedException When any stage leaves the supported subset.
     */
    public function explore(Stmt\Function_|Stmt\ClassMethod $function, ?VerificationScope $scope = null): ExplorationData
    {
        return $this->explored($function, $scope, true);
    }

    /**
     * Explores a function and compiles its contracts on every path.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Annotated function declaration.
     * @param VerificationScope|null $scope Source declarations and verified callees, or null.
     * @param bool $admission Whether to compile which results the contract admits besides the returned ones.
     * @return ExplorationData Explored paths.
     * @throws UnsupportedException When any stage leaves the supported subset.
     */
    private function explored(Stmt\Function_|Stmt\ClassMethod $function, ?VerificationScope $scope, bool $admission): ExplorationData
    {
        $this->engine->size()->begin();
        $signatures = $scope === null ? $this->signatures : $this->signatures->withEnums($scope->classes()->enums())->withClasses($scope->classes());
        $self = $function instanceof Stmt\ClassMethod ? $scope?->declarations()->classOf($function) : null;
        $this->engine->enums()->begin($scope?->classes()->enums(), $self);
        $this->contractCompiler->enums()->begin($scope?->classes()->enums(), $self);
        $entry = $this->beginHeap($function, $scope);
        $signature = $this->withReceiver($signatures->read($function, $this->engine->integers()), $function, $scope);
        if ($admission) {
            $this->describeReachable(array_values(array_map(static fn (ExpressionData $parameter): TypeInterface => $parameter->sort, $signature->parameters)));
        }
        foreach ($signature->defaults as $name => $default) {
            $this->constant($default)->convertTo($signature->parameters[$name]->sort);
        }
        $contracts = $this->contracts->read($function);
        $this->restrictFrame($contracts, $signature, $entry);
        $precondition = $this->precondition($signature, $contracts, $entry);
        $abstracts = $this->implementedContracts($function, $scope);
        $compatibility = $this->compatibility($signatures);
        $this->assertEntryCompatible($compatibility, $abstracts, $signature, $contracts, $entry);
        $construction = SignatureReader::isConstructor($function) ? $this->construction($function, $scope, $signature, $entry) : null;
        $calls = $scope === null ? null : $this->callResolver($scope, $function, $signatures);
        $loops = $this->loopResolver();
        $variables = $construction === null ? $signature->parameters : [...$signature->parameters, 'this' => $construction->object];
        $execution = $this->engine->analyse($this->body($function), $variables, $signature->returnSort, $calls, $loops, $construction?->heap ?? $entry, $this->throwables($scope));
        $ensured = $this->ensured($signature, $contracts, $execution, $construction?->object);
        $this->recordContractDefinedness($execution, $ensured);
        $exceptional = $this->exceptionalContract($contracts, $scope);
        $thrown = $this->thrown($signature, $exceptional, $execution);
        $this->recordExceptions($execution, $exceptional, $thrown);
        $this->recordInvariants($execution, $signature, $construction?->object);
        $this->recordCompatibility($compatibility, $execution, $abstracts, $signature, $entry, $scope);
        if ($construction !== null) {
            $this->recordConstruction($execution, $construction);
            $precondition = SmtBuilder::and($precondition, $construction->fact);
        }
        $result = $admission && !$signature->returnSort instanceof VoidType && $construction === null
            ? new ExpressionData($signature->returnSort, $this->signatures->naming()->symbolFor($this->signatures->naming()->resultVariable()))
            : null;
        $admitted = $result === null ? [] : $this->admitted($signature, $contracts, $execution, $result);
        $callResults = $calls?->symbols() ?? [];
        $symbols = [...$signature->symbols, ...$this->heapSymbols(), ...$callResults, ...$loops->symbols(), ...($result === null ? [] : [$result->term => $result->sort->smtSort()])];
        $precondition = SmtBuilder::and($precondition, $this->heapFacts());

        $abstractions = array_keys(array_filter([
            'the callee contracts' => $calls?->hasAbstracted() === true,
            'the loop invariants' => $loops->hasAbstracted(),
            'the state of supplied objects' => $this->readsSuppliedObjects($signature),
        ]));

        return new ExplorationData(
            $signature,
            $symbols,
            $precondition,
            array_map(static fn (ReturnPointData $point, ExpressionData $condition, ?string $admits): ReturnPathData => new ReturnPathData($point, $condition, $admits), $execution->returns, $ensured, $admitted === [] ? array_fill(0, count($ensured), null) : $admitted),
            array_map(static fn (ThrowPointData $point, ExpressionData $condition): ThrowPathData => new ThrowPathData($point, $condition, $exceptional->declared($point->exception)), $execution->throws, $thrown),
            $execution->obligations,
            $entry,
            $abstractions,
            $result,
            $construction?->object,
        );
    }

    /**
     * Adds the receiver of an instance method as the variable `this`: an existing object of the method's class, or a
     * case of its enum.
     *
     * @param SignatureData $signature Signature of the declared parameters.
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @param VerificationScope|null $scope Source declarations, or null.
     * @return SignatureData Signature whose parameters include `this` for instance methods.
     * @throws UnsupportedException When the method's class is not part of the verified source.
     */
    private function withReceiver(SignatureData $signature, Stmt\Function_|Stmt\ClassMethod $function, ?VerificationScope $scope): SignatureData
    {
        if (!$function instanceof Stmt\ClassMethod || $function->isStatic() || SignatureReader::isConstructor($function)) {
            return $signature;
        }

        $key = $scope?->declarations()->classOf($function) ?? throw new UnsupportedException('Unsupported instance method: its class is not part of a verified source.');
        $type = $scope->classes()->enums()->find($key) ?? $scope->classes()->objectType(new Node\Name\FullyQualified($scope->classes()->model($key)->name));
        $symbol = $this->signatures->naming()->receiverSymbol();

        return new SignatureData(
            [...$signature->parameters, 'this' => new ExpressionData($type, $symbol)],
            [...$signature->symbols, $symbol => $type->smtSort()],
            [...$signature->domain, $type->domain($symbol, $this->engine->integers())],
            $signature->returnSort,
            $signature->declarations,
            $signature->returnDeclaration,
            $signature->defaults,
        );
    }

    /**
     * Declares what the function may change: its modification targets, resolved with entry identities.
     *
     * @param ContractsData $contracts Function contracts.
     * @param SignatureData $signature Signature, including `this` for instance methods.
     * @param HeapData|null $entry Entry heap, or null where no object state is modelled.
     * @throws UnsupportedException For targets without object state or naming no object parameter.
     */
    private function restrictFrame(ContractsData $contracts, SignatureData $signature, ?HeapData $entry): void
    {
        if ($entry === null && $contracts->modifies !== []) {
            throw new UnsupportedException('Unsupported modification target: object state is not available.');
        }
        if ($entry === null) {
            return;
        }

        $frame = $this->frameResolver()->resolve($contracts->modifies, $signature->parameters, $entry->next);
        foreach ($this->heapScopes() as $heaps) {
            $heaps->restrict($frame);
        }
    }

    /**
     * Creates the resolver abstracting the calls of one function body by verified callee contracts.
     *
     * @param VerificationScope $scope Source declarations and verified callees.
     * @param Stmt\Function_|Stmt\ClassMethod $function Function whose body is analysed.
     * @param SignatureReader $signatures Signature reader resolving the source's class types.
     * @return ContractCallResolver Resolver sharing this verifier's readers, semantics and contract compiler.
     */
    protected function callResolver(VerificationScope $scope, Stmt\Function_|Stmt\ClassMethod $function, SignatureReader $signatures): ContractCallResolver
    {
        return new ContractCallResolver($scope, $function, $signatures, $this->contracts, $this->engine->integers(), $this->clauses(...), $this->contractCompiler->heaps(), $this->constant(...), $this->frameResolver(), $this->invariants(), $this->engine->size(), $this->engine->enums(), $this->engine->functions());
    }

    /**
     * Revokes verified results that assumed objects of a class well-formed whose trust the final results do not
     * establish, such as a class with a writing method that turned out not verified, and results that used a revoked
     * contract, until no result changes.
     *
     * @param VerificationScope $scope Source declarations and recorded results.
     * @param list<Stmt\Function_|Stmt\ClassMethod> $declarations Verified declarations.
     */
    public function settle(VerificationScope $scope, array $declarations): void
    {
        do {
            $trust = $this->classTrust($scope);
            $trust = $trust instanceof ScopeClassTrust ? $trust->settled() : $trust;
            $revoked = array_filter($declarations, fn (Stmt\Function_|Stmt\ClassMethod $function): bool => $this->revoke($scope, $trust, $function));
        } while ($revoked !== []);
    }

    /**
     * Revokes one verified result whose assumed well-formedness is not established.
     *
     * @param VerificationScope $scope Source declarations and recorded results.
     * @param ClassTrustInterface $trust Settled trust policy.
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified declaration.
     * @return bool True when the result was revoked.
     */
    private function revoke(VerificationScope $scope, ClassTrustInterface $trust, Stmt\Function_|Stmt\ClassMethod $function): bool
    {
        if ($scope->result($function)?->status !== VerificationStatus::Verified) {
            return false;
        }

        $distrusted = array_values(array_filter($scope->reliance($function), static fn (string $key): bool => !$trust->trusts($scope->classes()->model($key))));
        $revoked = array_values(array_filter($scope->dependencies($function), static fn (Stmt\Function_|Stmt\ClassMethod $callee): bool => $scope->result($callee)?->status !== VerificationStatus::Verified));
        $reason = match (true) {
            $distrusted !== [] => 'Relies on objects of ' . $scope->classes()->model($distrusted[0])->name . ' being well-formed, which its verified methods do not establish.',
            $revoked !== [] => 'Relies on the contract of ' . ($scope->result($revoked[0])?->name ?? $revoked[0]->name->toString()) . ', which is no longer verified.',
            default => null,
        };
        if ($reason === null) {
            return false;
        }

        $scope->record($function, $this->result($function, VerificationStatus::Unknown, $reason));

        return true;
    }

    /**
     * Creates the checker compiling class invariants.
     *
     * @return InvariantChecker Checker sharing the contract compiler.
     */
    protected function invariants(): InvariantChecker
    {
        return new InvariantChecker($this->contractCompiler);
    }

    /**
     * Records at each return that the receiver, the object a constructor creates and the returned object satisfy their
     * class invariants, and at each exception leaving the function that the receiver does. An object whose constructor
     * throws is never seen by other code.
     *
     * Other objects the function received satisfied them on entry, and only a method running on an object writes the
     * properties its invariants read, so they keep them; calls preserve them by their own obligations.
     *
     * @param ExecutionResultData $execution Explored body whose obligations receive the conditions.
     * @param SignatureData $signature Signature, including `this` for instance methods.
     * @param ExpressionData|null $object Object a constructor creates.
     */
    private function recordInvariants(ExecutionResultData $execution, SignatureData $signature, ?ExpressionData $object): void
    {
        $checker = $this->invariants();
        $received = array_values(array_filter([$signature->parameters['this'] ?? null, $object], static fn (?ExpressionData $value): bool => $value !== null && $checker->applies($value)));
        foreach ($execution->returns as $return) {
            $values = $checker->applies($return->value) ? [...$received, $return->value] : $received;
            if ($values === [] || $return->heap === null) {
                continue;
            }
            $holds = SmtBuilder::and(...array_map(static fn (ExpressionData $value): string => $checker->holds($value, $return->heap, $return->path), $values));
            $execution->obligations->add(ObligationEnum::ClassInvariant, SmtBuilder::and($return->path, SmtBuilder::not($holds)));
        }

        $receiver = $signature->parameters['this'] ?? null;
        foreach ($receiver === null ? [] : $execution->throws as $throw) {
            $holds = $throw->heap === null ? SmtBuilder::true() : $checker->holds($receiver, $throw->heap, $throw->path);
            $execution->obligations->add(ObligationEnum::ClassInvariant, SmtBuilder::and($throw->path, SmtBuilder::not($holds)));
        }
    }

    /**
     * Creates the meaning of a function's Throws declarations.
     *
     * @param ContractsData $contracts Function contracts.
     * @param VerificationScope|null $scope Source declarations, or null, where only PHP's exceptions are known.
     * @return ExceptionalContract Permitted exceptions and their conditions.
     * @throws UnsupportedException When a declared class is not a supported exception.
     */
    private function exceptionalContract(ContractsData $contracts, ?VerificationScope $scope): ExceptionalContract
    {
        return new ExceptionalContract($contracts->throws, $this->throwables($scope), $this->clauses(...), $this->contractCompiler->heaps());
    }

    /**
     * Returns the exception classes a function may name.
     *
     * @param VerificationScope|null $scope Source declarations, or null, where only PHP's exceptions are known.
     * @return ThrowableRegistry Exception classes.
     */
    private function throwables(?VerificationScope $scope): ThrowableRegistry
    {
        return ($scope?->classes() ?? $this->classes([]))->throwables();
    }

    /**
     * Compiles the conditions the Throws declarations impose where each exception leaves the function; parameters
     * keep their original values and no result exists. A constructor's object is not visible.
     *
     * @param SignatureData $signature Symbolic signature.
     * @param ExceptionalContract $exceptional Permitted exceptions.
     * @param ExecutionResultData $execution Explored body.
     * @return list<ExpressionData> Conditions per exception, in the order of $execution->throws.
     */
    private function thrown(SignatureData $signature, ExceptionalContract $exceptional, ExecutionResultData $execution): array
    {
        return array_map(static fn (ThrowPointData $throw): ExpressionData => $exceptional->ensured($throw, $signature->parameters), $execution->throws);
    }

    /**
     * Records each path on which an exception no declaration permits leaves the function, or a condition may be undefined.
     *
     * @param ExecutionResultData $execution Explored body whose obligations receive the conditions.
     * @param ExceptionalContract $exceptional Permitted exceptions.
     * @param list<ExpressionData> $thrown Conditions per exception.
     */
    private function recordExceptions(ExecutionResultData $execution, ExceptionalContract $exceptional, array $thrown): void
    {
        foreach ($execution->throws as $index => $throw) {
            if (!$exceptional->permits($throw->exception)) {
                $execution->obligations->add(ObligationEnum::ExceptionCoverage, $throw->path);
            }
            $execution->obligations->requireSafe(ObligationEnum::ContractDefinedness, $throw->path, $thrown[$index]);
        }
    }

    /**
     * Creates the resolver turning declared modification targets into object identities.
     *
     * @return FrameResolver Resolver shared by verified functions and their call sites.
     */
    protected function frameResolver(): FrameResolver
    {
        return new FrameResolver();
    }

    /**
     * Creates the policy deciding which classes' objects are assumed well-formed.
     *
     * @param VerificationScope $scope Source declarations and recorded results.
     * @return ClassTrustInterface Trust policy; by default, classes whose writers are verified.
     */
    protected function classTrust(VerificationScope $scope): ClassTrustInterface
    {
        return new ScopeClassTrust($scope, $this->contracts);
    }

    /**
     * Returns the statements to explore: a constructor returns null when its body completes.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @return list<Stmt> Body statements.
     */
    private function body(Stmt\Function_|Stmt\ClassMethod $function): array
    {
        $statements = $function->stmts ?? [];

        return SignatureReader::isConstructor($function)
            ? [...$statements, new Stmt\Return_(new Node\Expr\ConstFetch(new Node\Name('null')))]
            : $statements;
    }

    /**
     * Allocates the object a constructor creates: properties with defaults and promoted parameters are initialized,
     * the others are not, and `$this` may only be used to access the object's properties.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $constructor Constructor declaration.
     * @param VerificationScope|null $scope Source declarations, or null.
     * @param SignatureData $signature Constructor signature.
     * @param HeapData|null $entry Heap before the allocation.
     * @return ConstructionData Object, heap at the start of the body and allocation fact.
     * @throws UnsupportedException Without a scope, for unsupported classes or when `$this` escapes.
     */
    private function construction(Stmt\Function_|Stmt\ClassMethod $constructor, ?VerificationScope $scope, SignatureData $signature, ?HeapData $entry): ConstructionData
    {
        $key = $constructor instanceof Stmt\ClassMethod ? $scope?->declarations()->classOf($constructor) : null;
        if ($scope === null || $key === null || $entry === null) {
            throw new UnsupportedException('Unsupported constructor: its class is not part of a verified source.');
        }

        $this->assertThisDoesNotEscape($constructor);
        $class = $scope->classes()->model($key);
        $type = $scope->classes()->objectType(new Node\Name\FullyQualified($class->name));
        [$reference, $heap, $allocated] = $entry->allocate($class);
        foreach ($class->properties as $property) {
            $heap = match (true) {
                $property->promoted => $heap->withStored($property, $reference, $signature->parameters[$property->name]->convertTo($property->type)->term),
                $property->default !== null => $heap->withStored($property, $reference, $this->defaultValue($property)),
                default => $heap->withInitialized($property, $reference, false),
            };
        }
        foreach ($this->heapScopes() as $heaps) {
            $heaps->touch($class);
            $heaps->construct($reference);
        }

        return new ConstructionData(new ExpressionData($type, $reference), $heap, $allocated);
    }

    /**
     * Requires `$this` to be used only to access properties, so that no other code observes the object before its constructor returns.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $constructor Constructor declaration.
     * @throws UnsupportedException When `$this` is used in any other way.
     */
    private function assertThisDoesNotEscape(Stmt\Function_|Stmt\ClassMethod $constructor): void
    {
        $finder = new NodeFinder();
        $isThis = static fn (Node $node): bool => $node instanceof Node\Expr\Variable && $node->name === 'this';
        $uses = count($finder->find($constructor->stmts ?? [], $isThis));
        $accesses = count($finder->find($constructor->stmts ?? [], static fn (Node $node): bool => $node instanceof Node\Expr\PropertyFetch && $isThis($node->var)));
        if ($uses !== $accesses) {
            throw new UnsupportedException('Unsupported constructor: $this may only be used to access its properties.');
        }
    }

    /**
     * Records the constructor's obligations at each return: every property initialized and satisfying its refinement.
     *
     * @param ExecutionResultData $execution Explored body whose obligations receive the conditions.
     * @param ConstructionData $construction Constructed object.
     */
    private function recordConstruction(ExecutionResultData $execution, ConstructionData $construction): void
    {
        $type = ObjectType::of($construction->object->sort) ?? throw new \LogicException('Not an object.');
        $reference = $construction->object->term;
        foreach ($execution->returns as $return) {
            $heap = $return->heap ?? throw new \LogicException('Constructor returned without object state.');
            foreach ($type->model()->properties as $property) {
                $initialized = $heap->isInitialized($property, $reference);
                $execution->obligations->add(ObligationEnum::PropertyInitialization, SmtBuilder::and($return->path, SmtBuilder::not($initialized)));
                $refined = $property->refinement($heap->read($property, $reference));
                $execution->obligations->add(ObligationEnum::PropertyRefinement, SmtBuilder::and($return->path, $initialized, SmtBuilder::not($refined)));
            }
        }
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
        $value = $this->constant($property->default ?? throw new \LogicException('No default.'))->convertTo($property->type);

        return $value->isSafe() ? $value->term : throw new UnsupportedException("Unsupported default of {$property->slot()}.");
    }

    /**
     * Compiles a constant expression, such as the default of a property or parameter, and establishes that PHP can evaluate it.
     *
     * @param Node\Expr $expression Constant expression.
     * @return ExpressionData Compiled value, whose evaluation is safe.
     * @throws UnsupportedException When the expression is unsupported or may fail.
     */
    private function constant(Node\Expr $expression): ExpressionData
    {
        $value = $this->engine->constant($expression);

        return $value->isSafe() || $this->solver->check([], SmtBuilder::not($value->safe))->status === SolverStatus::Unsatisfiable
            ? $value->withoutSafety()
            : throw new UnsupportedException('Unsupported constant expression: it is not known to evaluate without an error or overflow.');
    }

    /**
     * Starts the heap services of one analysis and returns the heap at entry.
     *
     * A heap is modelled only where the source declares classes, so functions of sources without classes keep
     * their solver constants.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function whose body is analysed.
     * @param VerificationScope|null $scope Source declarations, or null.
     * @return HeapData|null Entry heap, or null where no object state is modelled.
     */
    private function beginHeap(Stmt\Function_|Stmt\ClassMethod $function, ?VerificationScope $scope): ?HeapData
    {
        $base = $scope?->classes()->hasClasses() === true ? $this->signatures->naming()->heapPrefix() : null;
        $class = $function instanceof Stmt\ClassMethod ? $scope?->declarations()->classOf($function) : null;
        $trust = $scope === null ? null : $this->classTrust($scope);
        $classes = $base === null ? [] : $scope->classes()->modelsUsedBy($function, [...$scope->declarations()->callees($function), ...$scope->classes()->methodsCalledBy($function)]);
        foreach ($this->heapScopes() as $heaps) {
            $heaps->begin($base, $class, $trust, $classes);
        }

        return $this->engine->heaps()->entry();
    }

    /**
     * Tells whether the analysis read object state of parameters, whose entry values may include states no
     * execution reaches, so that a violation using them is only a candidate.
     *
     * @param SignatureData $signature Symbolic signature.
     * @return bool True when some parameter is an object and object state was read.
     */
    private function readsSuppliedObjects(SignatureData $signature): bool
    {
        $objects = array_filter($signature->parameters, static fn (ExpressionData $parameter): bool => ObjectType::of($parameter->sort) !== null);
        $observed = array_filter($this->heapScopes(), static fn (HeapScope $heaps): bool => $heaps->observed());

        return $objects !== [] && $observed !== [];
    }

    /**
     * Lists the distinct heap services of program and contract compilation.
     *
     * @return list<HeapScope> One scope when the compilers share it, as by default.
     */
    private function heapScopes(): array
    {
        $program = $this->engine->heaps();
        $contract = $this->contractCompiler->heaps();

        return $program === $contract ? [$program] : [$program, $contract];
    }

    /**
     * Introduces the state of all objects reachable from parameters, whether or not the function uses it.
     *
     * @param list<TypeInterface> $types Types of parameters or properties.
     * @param array<string, true> $known Classes introduced already.
     */
    private function describeReachable(array $types, array &$known = []): void
    {
        foreach (array_filter(array_map(ObjectType::of(...), $types)) as $type) {
            if (!isset($known[$type->key])) {
                $known[$type->key] = true;
                array_map(static fn (HeapScope $heaps) => $heaps->touch($type->model()), $this->heapScopes());
                $this->describeReachable(array_values(array_map(static fn (PropertyModelData $property): TypeInterface => $property->type, $type->model()->properties)), $known);
            }
        }
    }

    /**
     * Collects the solver constants object state introduced.
     *
     * @return array<string, string> Constant name mapped to its SMT sort.
     */
    private function heapSymbols(): array
    {
        return array_merge(...array_map(static fn (HeapScope $heaps): array => $heaps->symbols(), $this->heapScopes()));
    }

    /**
     * Builds the facts that hold of the entry heap for the classes used.
     *
     * @return string Boolean SMT term.
     */
    private function heapFacts(): string
    {
        return SmtBuilder::and(...array_map(static fn (HeapScope $heaps): string => $heaps->facts(), $this->heapScopes()));
    }

    /**
     * Builds the condition that every object parameter denotes an existing object of its class, well-formed if the
     * class is trusted; parameters may alias.
     *
     * @param SignatureData $signature Symbolic signature.
     * @param HeapData|null $entry Entry heap, or null where no object state is modelled.
     * @return string Boolean SMT term.
     * @throws UnsupportedException When an object parameter has no heap to live in.
     */
    private function objectDomain(SignatureData $signature, ?HeapData $entry): string
    {
        $objects = array_values(array_filter($signature->parameters, static fn (ExpressionData $parameter): bool => ObjectType::of($parameter->sort) !== null));
        if ($objects !== [] && $entry === null) {
            throw new UnsupportedException('Unsupported object parameter: object state is not available.');
        }

        return SmtBuilder::and(...array_map(fn (ExpressionData $parameter): string => $this->engine->heaps()->objectFacts($parameter, $entry ?? throw new \LogicException('No heap.')), $objects));
    }

    /**
     * Creates the resolver abstracting the loops of one function body by their invariants and measures.
     *
     * @return ContractLoopResolver Resolver sharing this verifier's symbol naming and contract compiler.
     */
    protected function loopResolver(): ContractLoopResolver
    {
        return new ContractLoopResolver(new LoopContractReader(), $this->signatures->naming(), $this->clauses(...), $this->expression(...));
    }

    /**
     * Reports an obligation that could not be established as unknown.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified function.
     * @param ObligationViolationData $violation Unestablished obligation.
     * @return VerificationResult Unknown result with the solver's counterexample.
     */
    private function violationResult(Stmt\Function_|Stmt\ClassMethod $function, ObligationViolationData $violation): VerificationResult
    {
        $message = "Cannot establish {$violation->obligation->description()}. " . $violation->result->diagnostic;

        return $this->result($function, VerificationStatus::Unknown, $message, $violation->result->model);
    }

    /**
     * Builds the feasible, well-defined precondition from parameter domains, declared refinements and preconditions.
     *
     * @param SignatureData $signature Symbolic signature.
     * @param ContractsData $contracts Function contracts.
     * @param HeapData|null $entry Entry heap the preconditions read, or null where no object state is modelled.
     * @return string SMT precondition.
     * @throws UnsupportedException When the precondition may be undefined, is unsatisfiable or is undecided.
     */
    private function precondition(SignatureData $signature, ContractsData $contracts, ?HeapData $entry): string
    {
        $domain = SmtBuilder::and($this->domain($signature, $entry), $signature->refinement($signature->parameters));
        $requires = $this->contractCompiler->heaps()->within($entry, fn (): ExpressionData => $this->clauses($contracts->requires, $signature->parameters));
        $domain = SmtBuilder::and($domain, $this->heapFacts());
        $symbols = [...$signature->symbols, ...$this->heapSymbols()];
        $this->assertDefined($symbols, $domain, $requires);
        $precondition = SmtBuilder::and($domain, $requires->term);
        $feasibility = $this->solver->check($symbols, $precondition);

        return match ($feasibility->status) {
            SolverStatus::Satisfiable => $precondition,
            SolverStatus::Unsatisfiable => throw new UnsupportedException('Preconditions are unsatisfiable.'),
            SolverStatus::Unknown => throw new UnsupportedException('Precondition feasibility unknown. ' . $feasibility->diagnostic),
        };
    }

    /**
     * Builds what every call guarantees about the inputs regardless of the preconditions: parameter domains, existing
     * well-formed objects and the invariants of trusted classes.
     *
     * @param SignatureData $signature Symbolic signature.
     * @param HeapData|null $entry Entry heap, or null where no object state is modelled.
     * @return string Boolean SMT term.
     */
    private function domain(SignatureData $signature, ?HeapData $entry): string
    {
        $domain = SmtBuilder::and(...[...$signature->domain, $this->objectDomain($signature, $entry)]);

        return $entry === null ? $domain : SmtBuilder::and($domain, ...array_map(fn (ExpressionData $parameter): string => $this->invariants()->assumed($parameter, $entry), array_values($signature->parameters)));
    }

    /**
     * Lists the interface methods with contracts that a method implements.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified declaration.
     * @param VerificationScope|null $scope Source declarations, or null.
     * @return list<Stmt\ClassMethod> Interface methods whose contracts the declaration must honour.
     */
    private function implementedContracts(Stmt\Function_|Stmt\ClassMethod $function, ?VerificationScope $scope): array
    {
        $implemented = $function instanceof Stmt\ClassMethod && $scope !== null ? $scope->classes()->implemented($function) : [];

        return array_values(array_filter($implemented, $this->contracts->hasContract(...)));
    }

    /**
     * Creates the checker relating implementations to the interface contracts they honour.
     *
     * @param SignatureReader $signatures Signature reader resolving the source's class types.
     * @return ContractCompatibility Checker sharing this verifier's readers and contract compiler.
     */
    protected function compatibility(SignatureReader $signatures): ContractCompatibility
    {
        return new ContractCompatibility($signatures, $this->contracts, $this->engine->integers(), $this->contractCompiler->heaps(), $this->clauses(...), $this->frameResolver());
    }

    /**
     * Requires an implementation to accept every call the interface contract allows and to change only what it allows.
     *
     * @param ContractCompatibility $compatibility Compatibility checker.
     * @param list<Stmt\ClassMethod> $abstracts Implemented interface methods with contracts.
     * @param SignatureData $signature Implementation signature, including `this`.
     * @param ContractsData $contracts Implementation contracts.
     * @param HeapData|null $entry Entry heap.
     * @throws UnsupportedException When compatibility cannot be established.
     */
    private function assertEntryCompatible(ContractCompatibility $compatibility, array $abstracts, SignatureData $signature, ContractsData $contracts, ?HeapData $entry): void
    {
        foreach ($abstracts as $abstract) {
            $heap = $entry ?? throw new UnsupportedException('Unsupported implementation: object state is not available.');
            $conflict = $compatibility->entryConflict($abstract, $signature, $contracts, $heap);
            $symbols = [...$signature->symbols, ...$this->heapSymbols()];
            $check = $this->solver->check($symbols, SmtBuilder::and($this->domain($signature, $entry), $this->heapFacts(), $conflict));
            if ($check->status !== SolverStatus::Unsatisfiable) {
                throw new UnsupportedException("Cannot establish contract compatibility with {$this->interfaceName($abstract)}: the implementation may require more or change more than the interface allows. {$check->diagnostic}");
            }
        }
    }

    /**
     * Records that the implementation ensures what the interface contracts promise at each return, and throws only
     * what they permit.
     *
     * @param ContractCompatibility $compatibility Compatibility checker.
     * @param ExecutionResultData $execution Explored body whose obligations receive the conditions.
     * @param list<Stmt\ClassMethod> $abstracts Implemented interface methods with contracts.
     * @param SignatureData $signature Implementation signature, including `this`.
     * @param HeapData|null $entry Entry heap.
     * @param VerificationScope|null $scope Source declarations, or null.
     */
    private function recordCompatibility(ContractCompatibility $compatibility, ExecutionResultData $execution, array $abstracts, SignatureData $signature, ?HeapData $entry, ?VerificationScope $scope): void
    {
        foreach ($abstracts as $abstract) {
            $permitted = $this->exceptionalContract($this->contracts->read($abstract), $scope);
            foreach ($execution->throws as $throw) {
                $execution->obligations->add(ObligationEnum::ContractCompatibility, $compatibility->throwViolation($abstract, $signature, $throw, $permitted, $entry ?? throw new \LogicException('No heap.')));
            }
            foreach ($execution->returns as $return) {
                $execution->obligations->add(ObligationEnum::ContractCompatibility, $compatibility->returnViolation($abstract, $signature, $return, $entry ?? throw new \LogicException('No heap.')));
            }
        }
    }

    /**
     * Names an interface method for messages.
     *
     * @param Stmt\ClassMethod $abstract Interface method.
     * @return string Description such as `interface method area()`.
     */
    private function interfaceName(Stmt\ClassMethod $abstract): string
    {
        return 'interface method ' . $abstract->name->toString() . '()';
    }

    /**
     * Requires the preconditions to be well-defined for every value allowed by the parameter types.
     *
     * @param array<string, string> $symbols Solver constants of the signature and entry heap.
     * @param string $domain Condition on typed inputs and the entry heap.
     * @param ExpressionData $requires Conjunction of the preconditions.
     * @throws UnsupportedException When some typed input may make a precondition undefined.
     */
    private function assertDefined(array $symbols, string $domain, ExpressionData $requires): void
    {
        $undefined = $requires->isSafe() ? null : $this->solver->check($symbols, SmtBuilder::and($domain, SmtBuilder::not($requires->safe)));
        if ($undefined !== null && $undefined->status !== SolverStatus::Unsatisfiable) {
            throw new UnsupportedException('Cannot establish ' . ObligationEnum::ContractDefinedness->description() . '. ' . $undefined->diagnostic);
        }
    }

    /**
     * Compiles the conjunction of postconditions at each return; parameters keep their original values.
     *
     * @param SignatureData $signature Symbolic signature.
     * @param ContractsData $contracts Function contracts.
     * @param ExecutionResultData $execution Explored body.
     * @param ExpressionData|null $object Object a constructor creates, visible as `$this`; null for other functions.
     * @return list<ExpressionData> Conjunction of the postconditions and the return declaration's refinements per return, in the order of $execution->returns.
     */
    private function ensured(SignatureData $signature, ContractsData $contracts, ExecutionResultData $execution, ?ExpressionData $object = null): array
    {
        return array_map(function (ReturnPointData $return) use ($signature, $contracts, $object): ExpressionData {
            $scope = $signature->withResult($signature->parameters, $this->signatures->naming()->resultVariable(), $return->value);
            $scope = $object === null ? $scope : [...$scope, 'this' => $object];
            $ensures = $this->contractCompiler->heaps()->within($return->heap, fn (): ExpressionData => $this->clauses($contracts->ensures, $scope), $return->path);

            return new ExpressionData(SortEnum::Bool, SmtBuilder::and($signature->returnRefinement($return->value->term), $ensures->term), $ensures->safe);
        }, $execution->returns);
    }

    /**
     * Builds, for each return, the condition that the contract admits a result in the object state of that return.
     *
     * @param SignatureData $signature Symbolic signature.
     * @param ContractsData $contracts Function contracts.
     * @param ExecutionResultData $execution Explored body.
     * @param ExpressionData $result Any value of the return type.
     * @return list<string> Boolean SMT terms in the order of $execution->returns.
     */
    private function admitted(SignatureData $signature, ContractsData $contracts, ExecutionResultData $execution, ExpressionData $result): array
    {
        $returns = array_map(static fn (ReturnPointData $return): ReturnPointData => new ReturnPointData($return->path, $result, $return->heap), $execution->returns);
        $conditions = $this->ensured($signature, $contracts, new ExecutionResultData($returns, $execution->obligations, []));
        $domain = $result->sort->domain($result->term, $this->engine->integers());

        return array_map(static fn (ExpressionData $condition): string => SmtBuilder::and($domain, $condition->safe, $condition->term), $conditions);
    }

    /**
     * Records each return path on which a postcondition may be undefined.
     *
     * @param ExecutionResultData $execution Explored body whose obligations receive the conditions.
     * @param list<ExpressionData> $ensured Postcondition conjunction per return.
     */
    private function recordContractDefinedness(ExecutionResultData $execution, array $ensured): void
    {
        foreach ($execution->returns as $index => $return) {
            $execution->obligations->requireSafe(ObligationEnum::ContractDefinedness, $return->path, $ensured[$index]);
        }
    }

    /**
     * Builds the condition that some exit of the function violates the conditions imposed there.
     *
     * @param list<ReturnPathData>|list<ThrowPathData> $exits Returns, or exceptions leaving the function.
     * @return string SMT disjunction of violating paths.
     */
    private function violations(array $exits): string
    {
        return SmtBuilder::or(...array_map(
            static fn (ReturnPathData|ThrowPathData $exit): string => SmtBuilder::and($exit->point->path, SmtBuilder::not($exit->ensured->term)),
            $exits,
        ));
    }

    /**
     * Compiles contract expressions in a scope and combines them into one conjunction.
     *
     * @param list<string> $expressions Contract expressions in PHP syntax.
     * @param array<string, ExpressionData> $scope Variables visible to the contracts.
     * @return ExpressionData Conjunction that is safe only when every expression is safe.
     * @throws UnsupportedException When an expression is unsupported or not Boolean.
     */
    private function clauses(array $expressions, array $scope): ExpressionData
    {
        return $this->conjunction(array_map(fn (string $expression): ExpressionData => $this->contract($expression, $scope), $expressions));
    }

    /**
     * Combines Boolean contract expressions into one, keeping every safety condition.
     *
     * @param list<ExpressionData> $expressions Boolean expressions.
     * @return ExpressionData Conjunction that is safe only when every operand is safe.
     */
    private function conjunction(array $expressions): ExpressionData
    {
        return new ExpressionData(
            SortEnum::Bool,
            SmtBuilder::and(...array_map(static fn (ExpressionData $expression): string => $expression->term, $expressions)),
            SmtBuilder::and(...array_map(static fn (ExpressionData $expression): string => $expression->safe, $expressions)),
        );
    }

    /**
     * Compiles one contract expression with its well-definedness condition.
     *
     * @param string $expression Contract expression in PHP syntax.
     * @param array<string, ExpressionData> $scope Variables visible to the contract.
     * @return ExpressionData Boolean expression.
     * @throws UnsupportedException When the expression is unsupported or not Boolean.
     */
    private function contract(string $expression, array $scope): ExpressionData
    {
        return $this->expression($expression, $scope)->requireSort(SortEnum::Bool);
    }

    /**
     * Compiles one annotation expression of any sort with its well-definedness condition.
     *
     * @param string $expression Expression in PHP syntax.
     * @param array<string, ExpressionData> $scope Variables visible to the expression.
     * @return ExpressionData Compiled expression.
     * @throws UnsupportedException When the expression is unsupported.
     */
    private function expression(string $expression, array $scope): ExpressionData
    {
        $compiled = $this->contractCompiler->compileSideEffectFree($this->contracts->parse($expression), $scope);
        $this->engine->size()->reserve($compiled->term, $compiled->safe);

        return $compiled;
    }

    /**
     * Converts the postcondition check into a verification result.
     *
     * A violation found while call results are abstracted by callee contracts, or loops by their invariants, is
     * only a candidate, since the callees may never return the values it uses and the loop may never reach the
     * state it uses, so it is unknown rather than disproved.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified function.
     * @param SolverResult $check Solver outcome for the violation condition.
     * @param list<string> $abstractions Descriptions of the abstractions used; empty when the body was modelled exactly.
     * @return VerificationResult Verified, disproved or unknown result.
     */
    private function outcome(Stmt\Function_|Stmt\ClassMethod $function, SolverResult $check, array $abstractions): VerificationResult
    {
        return match ($check->status) {
            SolverStatus::Unsatisfiable => $this->result($function, VerificationStatus::Verified, 'All postconditions hold within the supported model.'),
            SolverStatus::Satisfiable => $abstractions !== []
                ? $this->result($function, VerificationStatus::Unknown, 'Postconditions do not follow from ' . implode(' and ', $abstractions) . '.', $check->model)
                : $this->result($function, VerificationStatus::Disproved, 'Postcondition violated.', $check->model),
            SolverStatus::Unknown => $this->result($function, VerificationStatus::Unknown, 'Solver could not decide. ' . $check->diagnostic),
        };
    }

    /**
     * Creates a result for the function.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified function.
     * @param VerificationStatus $status Outcome.
     * @param string $message Human-readable explanation.
     * @param string|null $counterexample Solver model, when available.
     * @param int|null $causeLine Line of the unsupported statement, when known.
     * @return VerificationResult Result naming the function and its line.
     */
    private function result(Stmt\Function_|Stmt\ClassMethod $function, VerificationStatus $status, string $message, ?string $counterexample = null, ?int $causeLine = null): VerificationResult
    {
        return new VerificationResult($this->name($function), $function->getStartLine(), $status, $message, $counterexample, causeLine: $causeLine);
    }

    /**
     * Returns the qualified name of a function or the name of a method.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @return string Display name.
     */
    private function name(Stmt\Function_|Stmt\ClassMethod $function): string
    {
        return $function instanceof Stmt\Function_
            ? ($function->namespacedName ?? $function->name)->toString()
            : $function->name->toString();
    }
}
