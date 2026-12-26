# Changelog

All notable changes to PHPVerify are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html). See [Versioning and compatibility](README.md#versioning-and-compatibility) for what counts as a compatible change.

## [Unreleased]

### Added

- Generated tests for objects in states that sequences of verified public method calls reach, such as an order that was filled and confirmed. The tests make the real calls first. Every call is proven to be permitted and to return, and every state is established with its aliasing; other sequences are not used. The search is bounded and claims no coverage of all states. See [Generated tests](README.md#generated-tests).
- `GenerationLimitsPolicy` bounds the calls, states, argument lists and solver queries for such states, and the seconds spent on one declaration.
- Objects whose constructor changes an object it is given, whose state after that is established.

### Changed

- `generate-tests --check` exits with 1 instead of 0 when it retains tests whose outcomes were not established, since it cannot confirm that they are current. A run without `--check` still keeps them and exits with 0. Migration: where a check now fails for this reason, verify the declaration again or let the solver decide it, for instance on a faster machine, or approve new tests with `--overwrite`.
- More tests are generated for classes with state-changing methods, so existing generated files of such classes are outdated until `generate-tests` runs again.
- `GenerationReportData` takes `check` last, optional. `TestFileStateEnum::isConfirmed()` tells whether a file is known to be current.
- `ObjectValue` takes the constructor arguments, the list of reachable objects as `ObjectStateData` and the calls. `ObjectBuilder` takes a `StateEstablisher`, a `SequenceExplorer` and a `GenerationSolver`, and `ObjectBuilder::build()` no longer takes a depth. Migration: only code that creates these itself needs a change; `TestPlanner::create()` is unchanged.

### Fixed

- Generation could wait for the solver to write out the state of objects until each query timed out.

### Known limitations

- Effects of `void` methods, returned objects and the state after an exception are still not asserted.
- Objects given to setup calls are used as constructed, and states that hold an object created inside a method are not established.
- The limit on integers for code with loops is a heuristic and does not bound the running time.

## [0.10.1] - 2026-12-26

Corrective release for generated tests and counterexamples. It adds no functionality. After upgrading, run `generate-tests` again: tests that relied on the defects below are no longer generated.

### Fixed

- A constructor that requires two arguments to be the same object was assumed to accept separate ones, so a generated test could assert a wrong outcome for the object. Such arguments are now rejected.
- An object was used although the next key of an array it holds was not known, for instance because a called function returns the array. It was then assumed to satisfy a precondition using `\PHPVerify\nextKey()` that the real object violates, so a generated test could assert a wrong outcome. Such objects are no longer used, and the reason is reported.
- A counterexample that the solver's timeout cut off is no longer reported or used as if it were complete.

## [0.10.0] - 2026-12-26

Tenth experimental release: enums, and PHPUnit tests generated from verified contracts. See [Enums](README.md#enums) and [Generated tests](README.md#generated-tests). It contains breaking changes for extensions; each entry under Changed states its migration where one is needed. The verification engine is not yet independently validated and must not be relied on as the only evidence of correctness in production.

### Added

- Unit and backed enums as finite types of their own: parameters, return values, properties, array elements, nullable values, strict identity, exhaustive `match`, and use across files.
- `->name`, `->value`, `cases()`, `from()` with `ValueError`, `tryFrom()`, enum methods with contracts, and contracts of implemented interfaces.
- `phpverify generate-tests`, `phpverify:generate-tests` for Laravel and Symfony, and `GenerationRunner`: PHPUnit tests for verified declarations, with a read-only `--check`. Handwritten and edited files are changed only when named with `--overwrite`, and tests are not removed only because a declaration is not verified or a solver query was undecided. The generated tests sample contracts and prove nothing.
- Generated inputs from symbolic paths and boundary values, including arrays, and objects created by verified constructors. Expected outcomes are asserted only where the contract and every path determine them; other inputs are skipped with the reason.
- `"tests"` in `phpverify.json`: `path` and `namespace` of generated tests.
- `SourceVerifier::explore()` and `FunctionVerifier::explore()`: the paths, conditions and symbols of a declaration as `ExplorationData`. `SourceVerifier::verifiedProject()`: the declarations of a project with their results.
- `TestPlanner`, `CandidateValuePolicy`, `GenerationLimitsPolicy` and `ValueInterface` as extension points; see [Extending](README.md#extending).

### Changed

- Declarations using enums are analysed instead of giving unknown, which can change the exit status of a run.
- `ExpressionCompiler` takes an `EnumScope` and `ClassRegistry` an `EnumRegistry`, both optional and last. Migration: a custom rule list needs `EnumCaseRule` and `EnumStaticCallRule` to support enums.
- `ClassRegistry::hasClasses()` is also true for sources that declare only enums.
- `TypeMapper`, `SignatureReader` and `PhpDocTypeParser` gained `withEnums()`, which returns a copy. Migration: a subclass keeps its state in properties that cloning preserves.
- A contract that uses `self`, `static` or `parent` as a class name gives unknown with that reason. Migration: write the fully qualified name.
- `ConfigurationData` takes the location of generated tests last, optional.

### Known limitations

- Enum traits, constants other than cases, ordering comparisons, `?->` and `from()` in contracts give unknown; see [Enums](README.md#enums).
- Tests are generated for functions, static methods and methods of objects a verified constructor creates. States that need further method calls, object results, `void` effects and successful constructor calls are reported, not tested.
- A weak contract determines few results, so most of its inputs are skipped.
- Undecided solver queries can make the selection differ between Z3 versions or much slower machines. Existing tests are then retained, and may be older than the contracts.
- Inputs with integers beyond 10,000 are skipped where the code has a `while`, `do` or `for` loop. The running time of other inputs is not bounded.

## [0.9.0] - 2026-12-26

Ninth experimental release: project-wide verification, a shared runner with configuration and JSON reports, default parameter values, and optional Laravel and Symfony commands. See [Several files](README.md#several-files). It contains breaking changes for extensions, and the command now verifies the files of one run together; each entry under Changed states its migration where one is needed. The verification engine is not yet independently validated and must not be relied on as the only evidence of correctness in production.

### Added

- `SourceVerifier::verifyProject()` verifies several separately parsed files whose declarations use each other, and the command verifies all selected files this way. Names declared in several files are never resolved. See [Several files](README.md#several-files).
- `VerificationRunner`, used by every entry point: source discovery, exclusions, `phpverify.json`, and text and JSON reports (`--config`, `--exclude`, `--format`). See [Running](README.md#running).
- Default parameter values of functions, methods and constructors, including promoted parameters. See [Function calls](README.md#function-calls).
- `phpverify:verify` for Laravel 12 and 13 (`PHPVerifyServiceProvider`) and Symfony 6.4, 7.4 and 8.2 (`PHPVerifyBundle`). Both are optional and need explicit registration; no dependency is added.
- `VerificationResult::$class`, `declaration()` and `$causeLine`, the line of an unsupported statement; `UnsupportedException::locate()` and `sourceLine()`.
- `examples/shop`: DTOs, a pricing service and order state transitions in several files.

### Changed

- The command verifies the files of one run together. A contract that was unknown because it used another file can now be verified or disproved, and so change the exit status. Migration: a name declared in several selected files is ambiguous for its users; run unrelated programs separately.
- The text report names methods `Class::method`, lists files of a directory in name order and problems after the results. An argument starting with `-` is an option; write `--` before such a path.
- Declarations with default parameters are analysed instead of giving unknown, and calls with a wrong number of arguments to them name the accepted range.
- A property default is evaluated with program arithmetic. One that overflows, which PHP rejects, previously took its mathematical value and now gives unknown.
- A declaration whose callee was verified after it, because methods of other classes share a name, is verified again instead of staying unknown.
- A loop that changes object state abstracts only the classes the function may use, so unrelated classes no longer add to its cost.
- `HeapScope::begin()` takes the classes a loop abstracts last. Migration: a custom caller passes the classes its analysis may use; using another class after such a loop gives unknown.
- A loop that calls a function PHPVerify does not know assumes that it may run user code even if the running process has loaded a function of that name, so results do not depend on the entry point.
- `SignatureReader::parameterName()` no longer rejects defaults, and `SignatureData` lists them last as `$defaults`. Migration: code that copies a `SignatureData` passes them on; an override that must keep rejecting defaults does so itself.

### Known limitations

- Defaults that use constants or `new`, named and unpacked arguments, and extra arguments give unknown.
- Framework classes, validation rules and constraints establish no facts.
- Classes renamed with `class_alias()` are not modelled, and the contract of an interface whose file is not selected is not checked.
- Laravel 11 and Symfony 8.0 and 8.1 were not tested.

## [0.8.0] - 2026-12-26

Eighth experimental release: `switch`, `match`, ternaries, `throw` expressions, effects in conditional operands, loose comparison and a bound on what one analysis accumulates. See [Conditional evaluation](README.md#conditional-evaluation). It contains breaking changes for extensions; each entry under Changed states its migration. The verification engine is not yet independently validated and must not be relied on as the only evidence of correctness in production.

### Added

- Assignments, calls and exceptions in the operands of `&&`, `||` and `??`, evaluated only where PHP evaluates them. Skipped operands may also read undefined variables.
- `$condition ? $a : $b` and `$value ?: $fallback` (`TernaryRule`), `match` (`MatchRule`) with `UnhandledMatchError` where no arm matches, and `throw` expressions, in program code; all but `throw` also in contracts.
- `switch` (`SwitchHandler`, `SwitchDispatchRule`) with fallthrough, `default` in any position, and `break`/`continue` levels counting loops and switches.
- `==` and `!=` (`LooseEqualityRule`) for operand types PHP compares without converting numbers and strings.
- `ConditionalEvaluationInterface`, `DecisionData`, `OutcomeData` and `AbstractConditionalRule`: an expression rule describes once how PHP evaluates a conditional construct.
- `AnalysisLimitsPolicy::maxAccumulatedLength()` (16 MiB by default) and `SymbolicSizeBudget`: bound what one function accumulates across all paths, checked before terms are built.

### Changed

- Analyses that exceeded PHP's `memory_limit` now give unknown (`Accumulated symbolic size limit exceeded.`). An analysis that completed only with a raised `memory_limit` may need a higher `maxAccumulatedLength()`.
- `ExecutionContextInterface` gained `evaluations()`, which returns every path of an expression. Migration: a custom handler continues each returned evaluation; one that keeps `evaluateWithEffects()` works as before and gives unknown where several paths result. A custom context provides the method.
- `ExecutionContextInterface` gained `size()`, the budget a handler reserves from before it continues a state on several branches. Migration: a custom context provides the method; a custom handler that branches a state reserves the path and condition of each further branch.
- `AbstractLoopHandler::enter()`, `effects()` and `condition()` return lists, one entry per path. Migration: an override returns a list and a caller continues each entry (`ConditionBranchData::exits()` lists the states of a failed condition).
- `SideEffectEvaluator::evaluate()` is replaced by `evaluations()`. `ThrowHandler` executes the statement as a throw expression.
- `ShortCircuitRule` and `CoalesceRule` implement `ConditionalEvaluationInterface` instead of `EvaluationOrderInterface`, and `CoalesceRule` no longer takes a `VariablePolicy`. Migration: a subclass that changes evaluation overrides `decision()`; a rule list passed to `ExpressionCompiler` that contains `CoalesceRule` also needs `IssetRule`, `BooleanConstantRule` for `&&` and `||`, and `StrictEqualityRule` for `match`.
- The default rules and handlers now support `match`, ternaries, `==`, `!=` and `switch`. Migration: a custom rule or handler for one of them must come before the defaults to keep taking effect.
- `ExpressionCompiler::isUnsupportedEffect()` no longer covers `throw`, which `UpdateScanData` lists as an effect. Migration: an override that must keep rejecting it adds `Expr\Throw_`.
- `CompletionStack::loops()` is renamed to `jumpTargets()` and counts every `JumpTargetInterface` frame. The message for too many levels reads `only N enclosing loops or switches.`
- `CompletionStack`, `ProofObligationCollector`, `ControlFlowExecutor`, `SideEffectEvaluator` and `ContractCallResolver` take an optional `SymbolicSizeBudget` last. Migration: direct construction passes `ExecutionEngine::size()` to share one limit.
- A call of a `void` function counts as false where a truth value is needed.

### Known limitations

- Two strings that may both be numeric, integers and strings, two arrays and two objects are not compared loosely; such comparisons give unknown.
- `if`, `!` and loop conditions still require a `bool`; `??=` is not supported.
- Every branch with effects continues on its own path, so sequences of such expressions reach the step limit as sequences of `if` do.

## [0.7.0] - 2026-12-26

Seventh experimental release: exceptions with `#[Throws]` contracts, `try`/`catch`/`finally` and `void` functions, for functions, methods and constructors. See [Exceptions](README.md#exceptions). It contains breaking changes for extensions; each entry under Changed states its migration. The verification engine is not yet independently validated and must not be relied on as the only evidence of correctness in production.

### Added

- `throw` statements and `#[Throws(X::class, ensures: '...')]` (`Throws`, `ContractKindEnum::Throws`, `ContractsData::$throws`, `ThrowsClauseData`, `ExceptionalContract`): permitted exceptions and the conditions under which they leave a function. Every declaration matching an exception applies. New obligation `ObligationEnum::ExceptionCoverage` (`Cannot establish exception coverage.`). Frames, class invariants of `$this` and interface contracts are checked on exceptional exits. See [Exceptions](README.md#exceptions).
- Exceptions thrown by called functions, methods and constructors (`CallInstanceData::$exceptions`, `CallExceptionData`), keeping the callee's changes to objects.
- `try`, `catch`, nested handlers, rethrowing and `finally` (`TryHandler`), including completions replaced by `finally`.
- Exception classes (`ThrowableRegistry`, `ThrowableClassesInterface`, `ThrowableType`, `ClassRegistry::throwables()`): common PHP exceptions and empty subclasses declared in the source. Only the class of an exception is modelled.
- `void` functions and methods (`VoidType`), and `return;` in them and in constructors.
- A completion stack (`CompletionStack`, `CompletionFrameInterface`, `CompletionData`, `CompletionEnum`) as the single route of returns, exceptions, breaks and continues.

### Changed

- `ExecutionContextInterface::addReturn()` is replaced by `completions()`, because an enclosing `finally` needs the whole state of a return, not only its value; the interface also gained `throwables()`. Migration: a handler calls `$context->completions()->complete(CompletionData::return($state, $value))`; a custom context provides both methods.
- `ObligationEnum` gained `ExceptionCoverage` and `ContractKindEnum` gained `Throws`. Migration: an exhaustive `match` over them needs an arm.
- `ExecutionEngine::analyse()` takes an optional `ThrowableClassesInterface` last. Migration: an override adds the parameter and passes it on.
- `SideEffectEvaluator`'s constructor takes the `CompletionStack` before the call resolver, and `LoopContext`'s an optional one last. Migration: direct construction passes the stack of the analysed body.
- `ExecutionResultData` requires `$throws` and `CallInstanceData` requires `$exceptions` as its fourth argument, before `$heap`, so an extension that rebuilds one cannot drop exceptions unnoticed. Migration: pass on the exceptions of the original, or `[]` for a call that cannot throw.
- A handler's `VariableEffectsInterface::modifiedVariables()` must include changes on paths ending in a completion, since an enclosing `try` may resume them. Migration: a custom handler that returns or throws lists the variables its expressions change; an omission inside a loop gives unknown.

### Known limitations

- Only the class of an exception is modelled. Exceptions that declare members or implement interfaces, `getMessage()` and other reads, `instanceof`, and exceptions stored in arrays or properties or used as parameters or return values give unknown.
- Runtime errors, such as a division by zero or an unmet precondition, are never treated as caught: they give unknown even inside a `try` that would catch PHP's error.
- `finally` blocks and calls that may throw multiply paths, so such functions reach the step limit sooner. Many paths with long contracts can exceed PHP's `memory_limit`, which ends the command without a result.
- `throw` inside a larger expression, `switch`, `match`, `goto` and non-literal `break`/`continue` levels give unknown.

## [0.6.1] - 2026-12-26

Soundness fix for 0.6.0. Upgrading is recommended for all users of 0.6.0; results that rely on named arguments of constructors or instance methods should be verified again.

### Fixed

- Named and unpacked arguments of object creations and instance method calls give unknown. Version 0.6.0 bound named arguments by position, so it could verify a contract PHP breaks when the names reorder them, as in `new Range(max: 1, min: 2)`. Function and static method calls were not affected. Compatibility: calls with named arguments that 0.6.0 verified are now unknown; pass the arguments by position. `FunctionCallPolicy` gained `bindsByPosition()`; no existing signature changed.

## [0.6.0] - 2026-12-26

Sixth experimental release: object-oriented verification of final classes declared in the analysed source, with objects in a symbolic heap, constructors, properties, instance methods, modification frames, aliasing, loops that change object state, class invariants and interface contracts. See [Objects](README.md#objects). The verification engine is not yet independently validated and must not be relied on as the only evidence of correctness in production.

### Added

- Final classes of the source as parameter, return and property types (`ObjectType`, `ClassModelsInterface`, `ClassRegistry`, `ClassModelData`, `PropertyModelData`, `VisibilityEnum`), nullable object references, and `TypeMapper::withClasses()` / `SignatureReader::withClasses()` to resolve them. Unsupported declarations (not `final`, abstract, inheritance, traits, property hooks on ordinary or promoted properties, magic methods other than `__construct`, declared more than once) give unknown with a reason from the overridable `ClassRegistry::unsupportedDeclaration()` and `supportedMagicMethods()`.
- A symbolic heap (`HeapData`, `HeapScope`): objects are references, so assignment, arguments and returns copy references and every alias sees each change. Each property has a value and an initialization state; `new` allocates a reference distinct from every existing object, including objects reachable through properties. `SymbolicStateData` carries the heap (`$heap`, `withHeap()`, `entry(..., $heap)`), `ExecutionEngine::analyse()` takes an optional entry heap, and `ExecutionContextInterface::heaps()` exposes the heap services.
- Property reads and writes (`PropertyFetchRule`; plain assignments in `SideEffectEvaluator`), with separate read and write visibility (`ExpressionCompiler::allowsRead()`, `allowsWrite()`), `readonly`, typed properties, defaults and declared refinements (`@var`). A property is read when its operand is evaluated, so a later call in the same expression, argument list or element assignment does not change the value read: operands evaluated before a later effect are bound under `ExpressionCompiler::evaluatedName()`. `PropertyModelData::$setVisibility` keeps the declared `private(set)`, `protected(set)` or `public(set)`; without one, `readonly` narrows writes to the class, so a readonly property cannot be initialized from outside. New obligations `ObligationEnum::PropertyInitialization` and `PropertyRefinement`; reading an uninitialized property gives unknown.
- Constructors and `new`: promoted properties, initialization of every typed property without a default (`Cannot establish property initialization.`), constructor contracts checked at `new` (`ConstructionData`), which needs access to the constructor. `DeclarationRegistry::accessible()` decides the visibility of static, instance and constructor calls alike; calls, reads and writes share `VisibilityEnum::admits()`.
- Instance methods and `$this` (`SymbolNamingPolicy::receiverSymbol()`), called through `ObjectCallResolverInterface::instantiateIn()` and bound statically through the receiver's final class; the receiver must be non-null. `CallResultRule` handles method calls and `new`.
- `#[Modifies('$object')]` and `#[Modifies('$object->property')]` (`Modifies`, `ContractsData::$modifies`, `ContractKindEnum::Modifies`, `FrameTargetData`, `FrameResolver`, `FrameData`, `FrameEntryData`): the objects and properties a declaration may change, resolved with the identities on entry. Every property write and call is checked against the frame (`ObligationEnum::FrameCondition`, `Cannot establish frame condition.`), even through aliases; objects created during the call are exempt.
- `\PHPVerify\old(expression)` in postconditions (`OldRule`), evaluated in the entry heap.
- Class trust (`ClassTrustInterface`, `ScopeClassTrust`, `FunctionVerifier::classTrust()`): objects of a class whose constructor and property-writing methods are verified with contracts may be assumed well formed on entry. `PropertyWriteScanner` counts methods containing `eval`, `include`, `require` or a property referenced in an array as writers. `FunctionVerifier::settle()`, called by `SourceVerifier` after all declarations are verified, revokes to unknown every result relying on a distrusted class or on a contract that is no longer verified, transitively (`VerificationScope::rely()`, `reliance()`, `depend()`, `dependencies()`).
- Loops that change object state (`LoopHeapEffects`, `PropertyWriteScanner`): property storage is abstracted at the loop head, keeping objects outside the frame, initialized `readonly` values and initialization, and the back edges are checked against the abstraction.
- `#[Invariant('...')]` class invariants (`Invariant`, `ContractKindEnum::Invariant`, `ContractReader::invariants()`, `ClassModelData::$invariants`, `InvariantChecker`, `FunctionVerifier::invariants()`, `ObligationEnum::ClassInvariant`), under a visible-state discipline described in the README.
- Interface contracts (`ContractCompatibility`, `FunctionVerifier::compatibility()`, `ClassRegistry::implemented()`, `SignatureReader::readDeclaration()`, `ObligationEnum::ContractCompatibility`): implementations in final classes must accept every call the interface preconditions allow, change only what the interface frame allows and establish the interface postconditions. Interface methods are reported as unknown (`Abstract method: …`).
- Tests for objects, constructors, methods, aliasing, frames, loops, invariants and interfaces, compared with PHP execution, with extension tests for each new service.

### Changed

- **Methods without `#[Modifies]` may change no existing object.** Writing a property of an object that existed on entry, or calling a method that may, now needs a `#[Modifies]` target. Migration: add `#[Modifies('$this')]`, `#[Modifies('$this->property')]` or `#[Modifies('$parameter')]` to declarations that change objects.
- Instance methods are verified instead of giving unknown, and calls of instance methods, `new` and property accesses are supported. `SignatureReader` reports `Only concrete, non-reference functions and methods on 64-bit PHP are supported.`, and `this` is no longer a valid parameter name in `SymbolNamingPolicy`.
- `ExecutionContextInterface` gained `heaps()`. Migration: a custom context returns the `HeapScope` of its expression compiler (`ExpressionCompiler::heaps()`).
- `ObligationEnum` gained `PropertyInitialization`, `PropertyRefinement`, `FrameCondition`, `ClassInvariant` and `ContractCompatibility`. Migration: an exhaustive `match` over the enum needs arms for them.
- `ContractCallResolver` implements `ObjectCallResolverInterface` and its constructor takes the `HeapScope`, a constant compiler, and optionally a `FrameResolver` and an `InvariantChecker` after the existing arguments. `FunctionVerifier::callResolver()` takes the `SignatureReader` resolving the source's classes as a third argument. Migration: an override of `callResolver()` adds the parameter and passes it on; direct construction of `ContractCallResolver` passes the new arguments, as `FunctionVerifier::callResolver()` does.
- `CallInstanceData` has optional `$heap`, `$framed` and `$invariants` arguments, and `CallResultRule::arguments()` lists the receiver of a method call first.
- `VerificationScope`'s constructor takes an optional `ClassRegistry`; `ExpressionCompiler`'s an optional `HeapScope` (`heaps:`). `SignatureReader::withClasses()` and `TypeMapper::withClasses()` return copies resolving the source's classes.
- `ContractExpressionCompiler` installs `OldRule`, so `\PHPVerify\old()` is reserved in contracts. Migration: a custom contract compiler that should accept it extends `ContractExpressionCompiler`.
- Parameters typed with a class or interface that the analysis cannot model now report why (`Unsupported class type …`), still as unknown.

### Known limitations

- Only final classes declared in the analysed source are supported, without inheritance, traits or property hooks; interface types, `parent::`, `static::`, dynamic calls, `clone` and `instanceof` give unknown. No closed world is assumed.
- Objects are trusted to be created through their constructor and changed only through analysed code; reflection, `Closure::bind` and unserialization are outside the model, and callers outside the analysed source must respect constructor and method preconditions. Public mutable properties of supplied objects cannot be read.
- Element writes to properties (`$this->items[] = ...`), explicit `return;` in constructors and freshness in contracts are unsupported; self-referential classes are not trusted during their own constructor.
- Loops that change object state abstract all property storage instead of single objects, at a cost that grows with the number of classes and properties; loop invariants must restate what later code needs.
- Invariants may read only private, protected or readonly properties of `$this` that hold no objects. Calling a method on `$this` while its invariant is broken gives unknown, and a class with invariants needs a constructor to be trusted.
- `throw`, `try`/`catch`/`finally`, `switch`, `match`, `goto` and non-literal `break`/`continue` levels give unknown.

## [0.5.0] - 2026-12-23

Fifth experimental release: byte strings, arrays as ordered maps, `foreach`, nullable types, explicit initialization states, presence tests and collection contracts. The verification engine is not yet independently validated and must not be relied on as the only evidence of correctness in production.

### Added

- Explicit initialization states: `InitializationEnum` (`Initialized`, `Uninitialized`, `Potential`), `SymbolicStateData::initialization()`, `listed()`, `withPotential()` and `entry()`, and the optional constructor arguments `$initialization` and `$unlisted`. A missing binding is no longer the only record of a variable's existence: a function body starts from `SymbolicStateData::entry()`, in which only the parameters exist, and a state built with the constructor treats unlisted variables as potentially initialized.
- `unset()` of local variables (`UnsetHandler` in the default handlers), after which they are definitely uninitialized; unsetting a missing variable has no effect.
- Tests for initialization states through branches, loops, nested loops, calls, `unset()` and custom handlers, compared with PHP execution.
- Nullable types: `?int`, `?bool` and `int|null` parameters and return types, the `null` constant (`NullConstantRule`), and strict equality between a nullable value and `null` or a value of its inner type. `TypeInterface`, implemented by `SortEnum`, `NullableType` and `NullType`, defines a value's SMT sort, domain and accepted values; `ExpressionData::convertTo()` converts a value to a type that accepts it, as returns and call arguments do. `SmtBuilder::preamble()` declares the `Nullable` datatype, and `SmtBuilder::nullableSort()`, `null()`, `some()`, `isNull()` and `nonNull()` build its terms.
- Tests for nullable values, parameters, returns, calls and loops, compared with PHP execution.
- `isset()`, `empty()` and `??` of local variables (`IssetRule`, `EmptyRule`, `CoalesceRule`, sharing `AbstractPresenceRule`). They give unknown for a potentially initialized variable. `ExpressionCompiler::inScope()` and `initialization()` let rules ask what the evaluated state establishes about a variable without a value; outside a state, as in contracts, an unbound variable is potentially initialized.
- `TypeInterface::nullness()`, `falsy()` and `withoutNull()`, `ExpressionData::withSafety()` and `convertsTo()`.
- Tests for presence tests through branches, `unset()`, loops and contracts, compared with PHP execution.
- Byte strings: `string` and `?string` parameters and returns (`ByteStringType`), literals (`StringLiteralRule`), concatenation and `.=` with PHP's conversions (`ConcatRule`, `TypeInterface::stringValue()`), offset reads with bounds as safety conditions (`OffsetReadRule`, `OffsetReadableInterface` with `offsetExists()` and `offsetValue()`), `empty()` of strings, and the built-in functions `strlen()`, `str_contains()`, `str_starts_with()` and `str_ends_with()` (`StrlenFunction`, `StringPredicateFunction`). Lengths and offsets count bytes. `SmtBuilder::string()`, `byteString()` and `unusedName()` build string literals, the byte domain and fresh let symbols.
- Tests for strings, compared with PHP execution on empty, `"0"`, UTF-8 and non-ASCII byte inputs.
- Arrays as ordered maps (`ArrayType`, `PhpArraySmt`): literals (`ArrayLiteralRule`), PHP key conversion, element reads, writes, compound assignments, increments and appends with PHP 8.3's next free element, nested reads and writes, `unset()` of elements, `isset()`, `empty()` and `??` of elements, identity, and the built-in functions `count()`, `array_key_exists()`, `key_exists()` and `array_is_list()` (`CountFunction`, `ArrayKeyExistsFunction`, `ArrayIsListFunction`). `OffsetWritableInterface` defines element writes and removal; `NeverType` is the element type of the empty array; `PresenceData` describes whether a variable or element is present, its value, and the safety of evaluating its offsets, which PHP evaluates even where the container does not exist. `isset()` requires an argument's offsets to be safe only where the earlier arguments are set, as PHP stops at the first one that is not set. `unset()` of an element evaluates its offset first, has no effect on `null`, reports an undefined variable as a read does, and gives unknown for a potentially initialized variable.
- Array parameters and returns with PHPDoc element types: `PhpDocReader` reads `@param`, `@return` and `@var` types and `PhpDocTypeParser` parses a restricted language (`list<T>`, `non-empty-list<T>`, `array<T>`, `array<K, T>`, `non-empty-array<K, T>`, nullable forms) into `DeclaredTypeData`, whose refinements are assumed of parameters and checked at call sites (`SignatureData::$declarations`, `refinement()`; `TypeMapper::declared()`). `int|string` and its synonym `array-key` declare any `int` or string value (`IntStringType`): `"5"` is not identical to `5`, `"0"` is falsy, and as an offset a value goes through PHP's key conversion (`AbstractIntStringType::arrayKey()`).
- Tests for arrays, compared with PHP execution on lists, maps with int and string keys, sparse keys and the empty array.
- `foreach` by value over arrays (`ForeachHandler` in the default handlers): iteration over a copy in insertion order, key variables of the new `ArrayKeyType`, keys as PHP stores them (compared with ints and strings through the new `IdentityComparableInterface`, sharing `AbstractIntStringType` with `IntStringType`, and storable in arrays declared `list<int|string>` or `list<array-key>`), invariants over the reserved contract function `\PHPVerify\position()` (`PositionRule`, installed by the new default contract compiler `ContractExpressionCompiler`), and termination without a declared measure. `LoopIteration::begin()` takes an optional intrinsic measure for such loops.
- Tests for `foreach`: copy semantics, order, keys, nesting, `break`, `continue 2`, termination and unsupported forms, compared with PHP execution.
- Collection contracts: `@return` refinements (`SignatureData::$returnDeclaration`, `returnRefinement()`) are checked on every return and assumed by callers; `@var` on assignments declares variable types (`VariableTypesInterface`, `UndeclaredVariableTypes`, `PhpDocVariableTypes`, the optional `ExecutionEngine` argument `$variableTypes` and `AssignmentHandler` argument `$types`); the reserved contract function `\PHPVerify\nextKey()` (`NextKeyRule`, `PhpArraySmt::appendInteger()`) gives the candidate key of an append, computed by the same semantics as `$a[] = ...`, without guaranteeing that the append succeeds. Reserved contract functions share `AbstractReservedFunctionRule`.
- Tests for collection contracts: elements, key existence, identity, declared refinements across calls and lists built in loops.
- Tests comparing offset safety in `isset()`, `empty()`, `??` and `unset()` with PHP, including absent and `null` containers, nested offsets, short-circuiting `isset()` arguments and unreachable paths, and tests comparing `int|string` values with PHP: identity, emptiness, string conversion and key conversion.
- `UnsupportedException::potentiallyInitialized()` builds the unknown result for a variable that may or may not exist.

### Changed

- At a loop head, a declared modified variable without a value at entry is now recorded as potentially initialized, and every edge back to the head must keep the initialization state of each other variable. A handler that introduces a variable it does not declare, or returns a state that no longer establishes which variables are uninitialized, now makes the loop unknown; previously the loop could be verified while its head state claimed the variable did not exist. Migration: declare every variable a handler assigns in `modifiedVariables()`, and derive returned states from the given state (`withVariable()`, `withoutVariables()`, `withPotential()`) instead of the constructor.
- `SymbolicStateData::withoutVariables()` now records the removed variables as definitely uninitialized when the state does not already establish it for unlisted variables.
- `unset()` of local variables is supported instead of giving unknown. A custom handler for `unset` must be prepended to take precedence over `UnsetHandler`.
- `ExpressionData::$sort`, `ExpressionData::requireSort()`, `SignatureData::$returnSort`, `ExecutionContextInterface::returnSort()`, `ExecutionEngine::analyse()`, `TypeMapper::sortFor()` and `LoopContractResolverInterface::fresh()` use `TypeInterface` instead of `SortEnum`. `SortEnum` implements `TypeInterface`, so comparisons with `SortEnum::Int` and `SortEnum::Bool` keep working; compare other types with `equals()`, use `name()` instead of `->value` and `smtSort()` instead of `smtName()`. Migration: a custom `LoopContractResolverInterface` must declare `fresh(string $variable, TypeInterface $sort)`, and a subclass of `ExecutionEngine` overriding `analyse()` must accept a `TypeInterface` return type. `IntegerSemanticsInterface::domain()` is unchanged; types delegate integer ranges to it.
- `TypeInterface` gained `nullness()`, `falsy()`, `withoutNull()`, `stringValue()` and `identical()`; a custom type must implement them.
- `TypeMapper::sorts()` and `TypeMapper::named()` use `TypeInterface` instead of `SortEnum` and map `string`. Migration: an override of `sorts()` returns `array<string, TypeInterface>`.
- Concatenation and compound concatenation (`.=`) are supported instead of giving unknown.
- A custom `Solver` must declare `SmtBuilder::preamble()` before the constants of each query; `Z3Solver::script()` does.
- `ReturnHandler` converts returned values to the declared return type (`convertTo()`), and callee arguments are converted to the parameter types, instead of requiring the same type.
- Unsupported declared types report `Only int, bool, string and array types, optionally nullable, are supported.`
- Unsafe operations report `Cannot establish operation safety.` instead of `Cannot establish integer safety.`, since string offsets and array elements are checked too (`ObligationEnum::IntegerSafety` keeps its name).
- A loop back edge converts a returning value to the head variable's type when that type accepts it, as `array<int>` accepts `[]` and `?int` an `int`, instead of giving unknown.
- `FunctionVerifier`'s default contract compiler is a `ContractExpressionCompiler`. Migration: a custom contract compiler that should accept `\PHPVerify\position()` extends `ContractExpressionCompiler`.
- `foreach` is supported instead of giving unknown. A custom handler for `foreach` must be prepended to take precedence over `ForeachHandler`.
- Element assignments (`$a[$k] = ...`, `$a[] = ...`) are supported instead of giving unknown; unsupported assignment targets report `Only assignments to local variables and their elements are supported.`
- `SignatureData` has an optional `$declarations` argument; `SignatureReader` takes an optional `PhpDocReader` and `TypeMapper` an optional `PhpDocTypeParser`.

### Known limitations

- All elements of an array have one type, optionally nullable; mixed element types, references, spreads, list destructuring, `foreach` by reference and array functions other than `count()`, `array_key_exists()`, `key_exists()` and `array_is_list()` give unknown.
- Element refinements of nested arrays (`list<list<int>>`) are neither assumed nor checked, and `@var` declares only a variable's type, not its refinements.
- Array queries involve quantifiers over positions, so the solver may answer unknown for satisfiable ones, notably for string values of `int|string` array parameters; long sequences of writes to large nested arrays can exceed the expression limits.
- Strings are byte sequences: string ordering, loose comparison, interpolation, offset writes, numeric strings used as numbers or offsets, `mb_*` and other string functions give unknown.
- A potentially initialized variable, such as one first assigned inside a loop and read after it, gives unknown in reads, presence tests and `unset()`.
- Objects, properties, instance methods, `switch`, `goto` and non-literal `break`/`continue` levels give unknown.

## [0.4.0] - 2026-12-23

Fourth experimental release: loops verified through invariants and termination measures, and declared variable effects of statement handlers. The verification engine is not yet independently validated and must not be relied on as the only evidence of correctness in production.

### Added

- `while`, `for` and `do`-`while` loops, verified through invariants and termination measures declared in a doc comment before the loop (`@invariant`, `@variant`). The invariant must hold on entry and be preserved on every path back to the loop head, including `continue`; the measure must be non-negative at the head and strictly decrease on those paths, not on `break` or `return`. Variables the loop may assign, including in nested loops, get fresh values of the same type within the integer range; others keep their values. Each loop form follows PHP's evaluation order: `for` initializers before the invariant, the step after the body and after `continue`, the `do`-`while` body before its condition, and changes made by a condition kept on exit. See [Loops](README.md#loops).
- `break` and `continue`, with literal levels validated against the enclosing loops.
- New obligations `ObligationEnum::LoopInvariantInitialization`, `LoopInvariantPreservation` and `LoopTermination`, reported as `Cannot establish loop invariant initialization.`, `Cannot establish loop invariant preservation.` and `Cannot establish termination.`.
- `LoopContractResolverInterface`; `ExecutionEngine::analyse()` and `ControlFlowExecutor` take an optional loop resolver as their last argument. `LoopContractReader`, `LoopContractsData` and `ContractLoopResolver`, with the overridable `FunctionVerifier::loopResolver()`.
- `AbstractLoopHandler`, `WhileHandler`, `ForHandler`, `DoWhileHandler` and `JumpHandler` in the default handlers; `LoopContext` and `LoopIteration`; `ExecutionContextInterface::loops()`.
- `VariableEffectsInterface`, through which statement handlers declare the variables a statement may assign, remove or retype, and `ExecutionContextInterface::modifiedBy()`, which resolves the declarations of nested statements through the registered handlers and the updates of expressions through `SideEffectEvaluator::modifiedVariables()`. Loops havoc exactly the declared variables, and every edge back to the head checks that each other variable keeps its exact value and each head variable its type, so a missing or wrong declaration gives unknown. All default handlers implement it. `AbstractLoopHandler::initial()` lists expressions evaluated once before the head, such as `for` initializers.
- `SymbolNamingPolicy::loopSymbol()`, `ProofObligationCollector::initialized()` and the public `UpdateValueRule::targetName()`.
- Tests for each loop form, jumps, nesting, measures, type changes, limits and annotation parsing, loops compared with PHP execution, and effects skipped by custom rules.

### Changed

- Expressions with effects other than updates and calls (`print`, `include`/`require`, `eval`, `exit`, `throw`, `yield`, `yield from`, shell execution, `clone`) are rejected wherever an expression is scanned, with `Unsupported side-effecting expression: …`. Previously a custom rule that skipped an operand, such as one folding `0 * …`, could discard them and verify the expression. Override `ExpressionCompiler::isUnsupportedEffect()` to change the set.
- `ExecutionContextInterface` has the new methods `loops()` and `modifiedBy()`. Migration: a custom implementation must return a `LoopContext`, for example `new LoopContext($compiler->integers())`, which makes loops give unknown, and may implement `modifiedBy()` by throwing `UnsupportedException` when it does not support loops.
- A custom statement handler whose statements occur inside a loop must implement `VariableEffectsInterface`; otherwise the loop gives `Unsupported loop: the handler of … does not declare which variables it changes.` Handlers used only outside loops need no change. Migration: implement `modifiedVariables()`, returning `[]` for a handler that changes no variable and `$context->modifiedBy([...])` for its nested statements and expressions.
- `ObligationEnum` has three new cases, checked after `CalleePrecondition` and before `ReturnCoverage`; an exhaustive `match` over the enum must handle them.
- Loops that previously gave unknown as unsupported statements are now analysed: with an invariant and measure they can be verified, and without a measure they give `Cannot establish termination.`. A custom handler list without the loop handlers keeps loops unsupported; a handler appended after the defaults no longer receives loops, `break` or `continue`. Migration: prepend it.
- A postcondition that does not follow while a loop is abstracted gives unknown with `Postconditions do not follow from the loop invariants.` (or `… from the callee contracts and the loop invariants.`), never disproved.

### Known limitations

- Invariants and measures are not inferred, and only one integer measure per loop is supported. Facts about assigned variables that the invariant does not state are lost after the loop.
- A variable first assigned inside a loop has no value at the loop head; after the loop it has a value only on exits that assign it (a `break`, a condition that assigns it, or a `do`-`while` body). Removing a variable that has a value at the head, or changing its type, gives unknown.
- A statement whose handler does not implement `VariableEffectsInterface` makes the enclosing loops unknown.
- `foreach`, `switch`, `goto` and non-literal `break`/`continue` levels give unknown.

## [0.3.0] - 2026-12-23

Third experimental release: modular verification of function calls through contracts and integer built-in functions. The verification engine is not yet independently validated and must not be relied on as the only evidence of correctness in production.

### Added

- Calls of annotated functions and static methods declared in the same source, verified modularly through the callee's contract. The callee's preconditions, with the arguments substituted, must hold at the call (new obligation `ObligationEnum::CalleePrecondition`, reported as `Cannot establish callee precondition.`), and the result is a fresh value of the callee's return type constrained only by its postconditions. A callee contract is used only when the callee itself is verified in the same run. Calls are supported in assignments, conditions, return values, nested calls and as statements; arguments are evaluated left to right and may contain updates.
- `SourceVerifier` verifies callees before their callers. A call on a call cycle (direct or mutual recursion) gives unknown.
- Built-in functions `abs()`, `min()` and `max()` for `int` arguments, in program code and contracts. `abs(PHP_INT_MIN)` is an integer-safety failure.
- `BuiltinFunctionInterface`, `BuiltinFunctionRegistry` and `BuiltinFunctionRule`: the registry of supported built-in functions, passed to `ExpressionCompiler` (`builtins:`, `builtins()`), shared with the default contract compiler and available through `ExecutionEngine::builtins()`. `intdiv()` is now `IntdivFunction` in this registry. The arguments of a built-in call are compiled by the new `ExpressionCompiler::compileOperands()` and must fit in the expression size limit together (`AnalysisLimitsPolicy::allowsExpressions()`) before the function builds its term; `SmtBuilder::let()` binds a term so it need not be repeated, which keeps `min()` and `max()` linear in their arguments.
- `CallResolverInterface` and `CallInstanceData`, through which the engine obtains callee contracts; `ExecutionEngine::analyse()` and `ControlFlowExecutor` take an optional resolver. `CallResultRule` compiles call results bound during evaluation; `ExpressionCompiler::isCall()` tells which calls are such effects.
- `DeclarationRegistry`, `VerificationScope` and `ContractCallResolver` in `PHPVerify\Verification`; `FunctionVerifier::scope()`, an optional `VerificationScope` argument of `FunctionVerifier::verify()` and the overridable `FunctionVerifier::callResolver()`.
- `FunctionCallPolicy::declaredFunction()` and `staticMethod()`, deciding which declared function or static method a call certainly invokes, and `SymbolNamingPolicy::callResultSymbol()`.
- `ProofObligationCollector::assumeEstablished()`.
- Tests for call resolution, callee preconditions and postconditions, recursion, unsupported call forms, limits, built-ins compared with PHP execution, and callers compared with PHP execution.

### Changed

- `IntegerDivisionRule` compiles only `/` and `%`; its `FunctionCallPolicy` constructor argument was removed. Migration: construct it as `new IntegerDivisionRule()`, and add `new BuiltinFunctionRule($policy, $registry)` to a complete custom rule list to keep `intdiv()`; without it `intdiv()` gives unknown.
- `AssignmentHandler` now also executes call statements (`f($x);`) and requires the discarded value to be safe, so a handler appended after the defaults no longer receives them. Migration: prepend a handler that should take over call statements.
- `FunctionVerifier::verifySupported()` takes an optional `VerificationScope`. Migration: a subclass overriding it must add the parameter `?VerificationScope $scope = null` and pass it on.
- `ObligationEnum` has the new case `CalleePrecondition`, checked after `IntegerSafety`; an exhaustive `match` over the enum must handle it.
- `AnalysisLimitsPolicy::maxSteps()` also counts calls, and instantiated callee contracts are subject to the expression limits.
- Every call form (function, method and static calls, `new` and first-class callables) is an effect of the expression unless a rule other than `CallResultRule` compiles it directly, whether or not `CallResultRule` is installed. A call in an operand that a rule skips, such as a custom rule folding `0 * f()`, now gives unknown instead of being discarded. Migration: a custom rule list without `CallResultRule`, such as one written for 0.2.0, keeps working for call-free expressions; add a rule that compiles a call directly to support it as a pure expression, or add `CallResultRule` to use callee contracts.
- A call of a function or static method in an expression evaluated without side effects, such as a contract, is rejected with `Unsupported call in an expression evaluated without side effects`; for the unqualified name of a built-in function the message suggests the fully qualified form, such as `\abs(...)`. An update or call in an operand a rule does not declare reports `Unsupported update or call in …`.

### Known limitations

- Each call is a separate abstraction, so a property that depends on two calls returning the same value holds only when the callee's postconditions determine the result. A postcondition that does not follow from the callee contracts gives unknown, never disproved.
- Calls in contracts, in the right operand of `&&` and `||`, recursive calls, calls of callees declared in other files, and dynamic, instance, `parent::` and `static::` calls give unknown. Named, unpacked and by-reference arguments, default and variadic parameters and argument type coercion are unsupported.

## [0.2.0] - 2026-12-22

Second experimental release: extended integer operators and side-effecting expressions. The verification engine is not yet independently validated and must not be relied on as the only evidence of correctness in production.

### Added

- Compound assignments `+=`, `-=`, `*=`, `/=` and `%=`, and prefix and postfix increment and decrement of `int` local variables and parameters. Prefix operators yield the new value and postfix operators the previous one; the new value is computed by the same expression rule as the corresponding binary operator and checked for overflow.
- Assignments, compound assignments and increments inside expressions and `if` conditions, including chained assignment (`$a = $b = $x`), applied in PHP evaluation order.
- Integer division `/` where the quotient is exact, truncated remainder `%`, and the global `intdiv()` function. A zero divisor, an inexact `/` (a float in PHP) and `PHP_INT_MIN / -1` or `intdiv(PHP_INT_MIN, -1)` are integer-safety failures and give unknown. The same operators are available in contracts, where `intdiv` must be written `\intdiv`.
- `ExecutionContextInterface::evaluateWithEffects()` returning the new `EvaluationData` (updated state and value), and `SymbolicStateData::withoutVariables()`.
- `EvaluationOrderInterface`, an optional contract for expression rules listing the operands PHP always evaluates, in order. Updates are applied only inside operands so declared; an update in any other operand, or under a rule that does not implement the interface, gives unknown, so a rule for a conditional construct such as `match` cannot apply updates of an unselected branch. All built-in rules with operands implement it; `ShortCircuitRule` declares only its left operand.
- `UpdateValueRule`, the default rule that compiles an update to the result its evaluation bound, and the now public `ExpressionCompiler::ruleFor()`.
- `ExpressionCompiler::compileSideEffectFree()`, the validated entry point for a whole expression that must not change variables, and `ExpressionCompiler::scan()`, the single bounded traversal collecting an expression's updates. Contracts and `ExecutionContextInterface::evaluate()` compile through `compileSideEffectFree()`; `compile()` remains the per-node entry point used by rules.
- `FunctionCallPolicy`, which decides which global function a name-resolved call certainly invokes, with `ExpressionCompiler`'s `functions:` parameter and `functions()` and `ExecutionEngine::functions()`. `IntegerDivisionRule` takes it as its constructor argument, and the default contract compiler shares the program compiler's policy.
- `AnalysisLimitsPolicy::maxExpressionNodes()` (constructor argument `expressionNodes`, default 4096): the number of syntax nodes traversed in one statement expression.
- Tests comparing the symbolic model with actual PHP execution for division, remainder, increments, compound assignments and evaluation-order edge cases.

### Changed

- `ExecutionContextInterface::evaluate()` now rejects expressions containing an assignment, compound assignment or increment anywhere, even in an operand a custom rule does not compile, with `UnsupportedException`, so a custom statement handler cannot drop the update; use `evaluateWithEffects()`. Code that implements `ExecutionContextInterface` itself must add `evaluateWithEffects()`.
- `AnalysisLimitsPolicy::maxSteps()` now also counts each assignment, compound assignment and increment, so a long assignment chain cannot bypass the step limit, and statement and contract expressions above `maxExpressionNodes()` give unknown. Bodies close to the limits may now give unknown; raise the limits through the policy if needed.
- A complete custom rule list passed to `ExpressionCompiler` keeps supporting update statements and returned updates; add `UpdateValueRule` to it to support updates nested inside other expressions. A custom rule with operands must implement `EvaluationOrderInterface` to allow updates inside them.
- `AssignmentHandler` now executes every update statement (assignment, compound assignment, increment and decrement). Its `VariablePolicy` constructor parameter and the protected `target()` method were removed: targets are validated with the program `ExpressionCompiler`'s `VariablePolicy`, the single authority for local variables. Migration: construct it as `new AssignmentHandler()` and override `VariablePolicy::nonLocal()` instead of `target()`.

### Known limitations

- An expression in which an updated variable is also read or written outside that update's own right-hand side (`$x + $x++`, `$x = $x++`) gives unknown, because PHP's result depends on when it fetches the variable operand. Updates in the right operand of `&&` and `||`, and in operands of rules that declare no evaluation order, give unknown.
- `??=`, `.=`, `**=` and the bitwise and shift operators and assignments are not supported.

## [0.1.0] - 2026-12-22

First experimental release. The verification engine is not yet independently validated and must not be relied on as the only evidence of correctness in production.

### Added

- Contract attributes `#[Requires]` and `#[Ensures]` with PHP expression syntax, mathematical integer arithmetic and `$result` for the return value.
- `SourceVerifier` and `FunctionVerifier` for verifying concrete named functions and static methods without executing them, returning `VerificationResult` values with a `VerificationStatus` of verified, disproved or unknown, a message and an optional counterexample.
- Symbolic execution of `int` and `bool` parameters and return types: literals, parameters, integer addition, subtraction, multiplication and negation, integer comparisons, same-type strict equality, Boolean negation and short-circuit operators, `return` and `if`/`elseif`/`else`.
- Local variables through plain assignment statements, including reassignment of locals and parameters, with per-path variable state and detection of reads of possibly unassigned variables.
- Signed 64-bit overflow checking of every reachable arithmetic intermediate, assigned value and integer literal.
- Contract well-definedness checking: a precondition or postcondition that may be undefined gives unknown.
- Bounded exploration (2048 statement executions) and expression size limit (64 KiB per compiled expression); exceeding a limit gives unknown.
- Z3 solver integration through the `Solver` interface; the command reads the Z3 executable from `PHPVERIFY_Z3`, defaulting to `z3` on `PATH`.
- `phpverify verify <file-or-directory> [...]` command with exit status 0 (all verified), 1 (at least one disproved) and 2 (unknown, error or no annotated declarations).
- Extension points: statement handlers, expression rules, integer model, contract semantics, analysis limits, type mapping, variable and symbol naming policies and solver, all replaceable through constructor arguments or overridable default methods.
- Docker Compose development environment.

### Known limitations

- Unsupported constructs always give unknown, never verified: loops, calls, arrays, strings, floats, objects and instance methods, references, compound assignment, increment/decrement, destructuring, `global`/`static` variables and assignment inside expressions.
- No analysis of callers, side effects, database state, dynamic typing or framework internals.
- A verified result covers only the specified contracts, typed inputs and supported model.
- Public API and extension contracts may still change in 0.x minor releases; changes are documented here with migration notes.

[Unreleased]: https://github.com/jbumaniss/phpverify/compare/v0.10.1...HEAD
[0.10.1]: https://github.com/jbumaniss/phpverify/compare/v0.10.0...v0.10.1
[0.10.0]: https://github.com/jbumaniss/phpverify/compare/v0.9.0...v0.10.0
[0.9.0]: https://github.com/jbumaniss/phpverify/compare/v0.8.0...v0.9.0
[0.8.0]: https://github.com/jbumaniss/phpverify/compare/v0.7.0...v0.8.0
[0.7.0]: https://github.com/jbumaniss/phpverify/compare/v0.6.1...v0.7.0
[0.6.1]: https://github.com/jbumaniss/phpverify/compare/v0.6.0...v0.6.1
[0.6.0]: https://github.com/jbumaniss/phpverify/compare/v0.5.0...v0.6.0
[0.5.0]: https://github.com/jbumaniss/phpverify/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/jbumaniss/phpverify/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/jbumaniss/phpverify/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/jbumaniss/phpverify/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/jbumaniss/phpverify/releases/tag/v0.1.0
