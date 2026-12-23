<?php

declare(strict_types=1);

namespace PHPVerify;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\Parser;
use PHPVerify\Analysis\Compiler\ContractExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExecutionResultData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Data\ReturnPointData;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionEngine;
use PHPVerify\Analysis\Heap\HeapScope;
use PHPVerify\Analysis\Semantics\MathematicalIntegerSemantics;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Contract\ClassRegistry;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Contract\LoopContractReader;
use PHPVerify\Contract\Data\ContractsData;
use PHPVerify\Contract\Data\SignatureData;
use PHPVerify\Contract\PhpDoc\PhpDocVariableTypes;
use PHPVerify\Contract\SignatureReader;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\SolverResult;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\Verification\ContractCallResolver;
use PHPVerify\Verification\ContractLoopResolver;
use PHPVerify\Verification\Data\ObligationViolationData;
use PHPVerify\Verification\DeclarationRegistry;
use PHPVerify\Verification\ObligationChecker;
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
     * Creates the scope in which the declarations of one source may call each other.
     *
     * @param list<Node> $nodes Name-resolved top-level nodes of the source.
     * @return VerificationScope Scope without results, resolving calls with the engine's function call policy.
     */
    public function scope(array $nodes): VerificationScope
    {
        return new VerificationScope(new DeclarationRegistry($nodes, $this->engine->functions()), $this->classes($nodes));
    }

    /**
     * Creates the registry of the classes one source declares; override to admit or reject class features.
     *
     * @param list<Node> $nodes Name-resolved top-level nodes of the source.
     * @return ClassRegistry Registry mapping property types with the signature reader's type mapper.
     */
    protected function classes(array $nodes): ClassRegistry
    {
        return new ClassRegistry($nodes, $this->signatures->types());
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
        try {
            return $this->verifySupported($function, $scope);
        } catch (UnsupportedException | Error $exception) {
            return $this->result($function, VerificationStatus::Unknown, $exception->getMessage());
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
        $signatures = $scope === null ? $this->signatures : $this->signatures->withClasses($scope->classes());
        $entry = $this->beginHeap($function, $scope);
        $signature = $signatures->read($function, $this->engine->integers());
        $contracts = $this->contracts->read($function);
        $precondition = $this->precondition($signature, $contracts, $entry);
        $calls = $scope === null ? null : $this->callResolver($scope, $function, $signatures);
        $loops = $this->loopResolver();
        $execution = $this->engine->analyse($function->stmts ?? [], $signature->parameters, $signature->returnSort, $calls, $loops, $entry);
        $ensured = $this->ensured($signature, $contracts, $execution);
        $this->recordContractDefinedness($execution, $ensured);
        $callResults = $calls?->symbols() ?? [];
        $symbols = [...$signature->symbols, ...$this->heapSymbols(), ...$callResults, ...$loops->symbols()];
        $precondition = SmtBuilder::and($precondition, $this->heapFacts());
        $violation = $this->obligations->firstViolation($symbols, $precondition, $execution->obligations);

        if ($violation !== null) {
            return $this->violationResult($function, $violation);
        }

        $postconditions = $this->postconditionViolations($execution, $ensured);

        $abstractions = array_keys(array_filter(['the callee contracts' => $callResults !== [], 'the loop invariants' => $loops->hasAbstracted()]));

        return $this->outcome($function, $this->solver->check($symbols, SmtBuilder::and($precondition, $postconditions)), $abstractions);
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
        return new ContractCallResolver($scope, $function, $signatures, $this->contracts, $this->engine->integers(), $this->clauses(...));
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
        foreach ($this->heapScopes() as $heaps) {
            $heaps->begin($base, $class);
        }

        return $this->engine->heaps()->entry();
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
        return SmtBuilder::and(...array_map(fn (HeapScope $heaps): string => $heaps->facts($this->engine->integers()), $this->heapScopes()));
    }

    /**
     * Builds the condition that every object parameter denotes an existing object of its class; parameters may alias.
     *
     * @param SignatureData $signature Symbolic signature.
     * @param HeapData|null $entry Entry heap, or null where no object state is modelled.
     * @return string Boolean SMT term.
     */
    private function objectDomain(SignatureData $signature, ?HeapData $entry): string
    {
        $objects = array_filter($signature->parameters, static fn (ExpressionData $parameter): bool => ObjectType::of($parameter->sort) !== null);
        foreach ($objects as $parameter) {
            $this->contractCompiler->heaps()->touch(ObjectType::of($parameter->sort)?->model() ?? throw new \LogicException('Not an object.'));
        }

        return SmtBuilder::and(...array_map(static fn (ExpressionData $parameter): string => $entry?->reaches($parameter) ?? throw new UnsupportedException('Unsupported object parameter: object state is not available.'), array_values($objects)));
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
        $domain = SmtBuilder::and(...[...$signature->domain, $this->objectDomain($signature, $entry), $signature->refinement($signature->parameters)]);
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
     * @return list<ExpressionData> Conjunction of the postconditions and the return declaration's refinements per return, in the order of $execution->returns.
     */
    private function ensured(SignatureData $signature, ContractsData $contracts, ExecutionResultData $execution): array
    {
        return array_map(function (ReturnPointData $return) use ($signature, $contracts): ExpressionData {
            $scope = [...$signature->parameters, $this->signatures->naming()->resultVariable() => $return->value];
            $ensures = $this->contractCompiler->heaps()->within($return->heap, fn (): ExpressionData => $this->clauses($contracts->ensures, $scope));

            return new ExpressionData(SortEnum::Bool, SmtBuilder::and($signature->returnRefinement($return->value->term), $ensures->term), $ensures->safe);
        }, $execution->returns);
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
     * Builds the condition that some return violates its postconditions.
     *
     * @param ExecutionResultData $execution Explored body.
     * @param list<ExpressionData> $ensured Postcondition conjunction per return.
     * @return string SMT disjunction of violating return paths.
     */
    private function postconditionViolations(ExecutionResultData $execution, array $ensured): string
    {
        $violations = array_map(
            fn (ReturnPointData $return, ExpressionData $postcondition): string => SmtBuilder::and($return->path, SmtBuilder::not($postcondition->term)),
            $execution->returns,
            $ensured,
        );

        return SmtBuilder::or(...$violations);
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
        return $this->contractCompiler->compileSideEffectFree($this->contracts->parse($expression), $scope);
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
     * @return VerificationResult Result naming the function and its line.
     */
    private function result(Stmt\Function_|Stmt\ClassMethod $function, VerificationStatus $status, string $message, ?string $counterexample = null): VerificationResult
    {
        return new VerificationResult($this->name($function), $function->getStartLine(), $status, $message, $counterexample);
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
