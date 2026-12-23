# PHPVerify

Experimental, framework-independent verification of PHP functions against explicit contracts. PHPVerify parses source without executing it and checks symbolic execution paths with Z3.

## Release status

The current release line is **0.4**, an experimental release of the symbolic verification engine with loops verified through invariants and termination measures. It verifies the [supported subset](#supported-subset) only and has not been independently validated; do not use it as the only evidence of correctness in production. Changes are listed in [CHANGELOG.md](CHANGELOG.md).

## Requirements

- 64-bit PHP 8.3+
- Composer
- Z3 executable on PATH (or set `PHPVERIFY_Z3`)

```sh
composer install
php bin/phpverify verify examples/reservation.php
composer test
```

## Installation

The package is not yet published on Packagist. Install a tagged release from GitHub through a VCS repository:

```sh
composer config repositories.phpverify vcs https://github.com/jbumaniss/phpverify
composer require --dev jbumaniss/phpverify:^0.4
```

Before 1.0, `^0.4` accepts patch releases of 0.4 only; a new minor release must be required explicitly.

## Contracts

```php
use PHPVerify\Requires;
use PHPVerify\Ensures;

#[Requires('$stock >= 0 && $quantity > 0')]
#[Ensures('$result >= 0 && $result <= $stock')]
#[Ensures('($quantity <= $stock && $result === $stock - $quantity) || ($quantity > $stock && $result === $stock)')]
function reserve(int $stock, int $quantity): int
{
    if ($quantity <= $stock) {
        return $stock - $quantity;
    }

    return $stock;
}
```

Installed as a development dependency, the executable is available at `vendor/bin/phpverify verify <path>`. Use syntactically and semantically valid PHP source (run PHP lint first). Only annotated declarations are checked. Preconditions are assumptions about already-typed arguments; a call from another annotated declaration of the same source must establish them (see [Function calls](#function-calls)). Contract strings use PHP expression syntax with mathematical integer arithmetic and `$result` representing the return value.

## Supported subset

Concrete named functions and static methods with `int`, `bool` or `string` parameters and return types, optionally nullable (`?int`, `int|null`); literals, `null`, `isset()`, `empty()` and `??` of local variables, parameters, integer addition/subtraction/multiplication/negation, integer division and remainder, string literals without interpolation, concatenation (`.` and `.=`), string offsets (`$s[$i]`), the built-in functions `intdiv()`, `abs()`, `min()`, `max()`, `strlen()`, `str_contains()`, `str_starts_with()` and `str_ends_with()`, integer comparisons, strict equality of values of the same type or of a nullable type with `null` or its inner type, Boolean negation and short-circuit operators; calls of annotated functions and static methods of the same source; return statements, `unset()` of local variables, if/elseif/else, and `while`, `for` and `do`-`while` loops with `break` and `continue`, verified through declared invariants and termination measures (see [Loops](#loops)). Each reachable arithmetic intermediate must remain in the signed 64-bit integer range. No application code is executed.

Integer division follows PHP exactly where the result is an `int` and is never modelled as a float:

| Operation | Result | Unsafe (gives **unknown**) |
| --- | --- | --- |
| `$a / $b` | the quotient, only when the division is exact | `$b === 0` (`DivisionByZeroError`); inexact division (PHP returns a float); `PHP_INT_MIN / -1` (float) |
| `$a % $b` | remainder with the sign of `$a` (`-7 % 3 === -1`, `7 % -3 === 1`) | `$b === 0` (`DivisionByZeroError`) |
| `intdiv($a, $b)` | quotient rounded toward zero | `$b === 0` (`DivisionByZeroError`); `intdiv(PHP_INT_MIN, -1)` (`ArithmeticError`) |

Built-in functions are recognised only when the call resolves to the global function: `\intdiv(...)`, or `intdiv(...)` in a file without a namespace and without a `use function` import, with plain positional arguments. Elsewhere a same-named function could be called instead, so the call gives **unknown** unless it resolves to a function declared in the source. In contracts, which are not name-resolved, write `\intdiv(...)`, `\abs(...)`, `\min(...)` and `\max(...)`. `abs($a)` takes one `int` and is unsafe for `PHP_INT_MIN` (PHP returns a float); `min()` and `max()` take two or more `int` arguments. Contracts use mathematical integers, so a division there is undefined only for a zero divisor or, with `/`, an inexact quotient. Division by a symbolic divisor is non-linear arithmetic; the solver may then answer unknown.

Local variables are supported through assignments (`$total = $a + $b;`), compound assignments (`+=`, `-=`, `*=`, `/=`, `%=`) and increment/decrement (`++$x`, `$x++`, `--$x`, `$x--`), as statements or inside expressions and conditions (`$y = $x++;`, `return ($x *= 2) + 1;`, `if (++$x > 3)`, `$a = $b = 0;`), including reassignment of locals and parameters. A prefix operator yields the new value and a postfix operator the previous one. A compound assignment or increment computes its new value with the same operator as the plain expression (`$x *= 2` as `$x * 2`, `$x++` as `$x + 1`), so the same overflow and division rules apply: incrementing `PHP_INT_MAX` gives **unknown**, because PHP turns the variable into a float, even when only the previous value of `$x++` is used. Only `int` variables can be incremented or compound-assigned. Each execution path keeps its own variable values, so an assignment inside one branch never affects a sibling branch. Assigned values are checked for overflow at the assignment, even when the variable is never used afterwards. Contracts always refer to the **original** parameter values; `$result` in a contract is always the return value, even if the body has a local named `$result`; locals cannot be referenced from contracts.

Updates are applied in PHP's evaluation order, but PHP fetches a plain variable operand only when its operator runs, so `$x + $x++` and `($x + 0) + $x++` differ. An expression is therefore supported only when each variable it updates appears nowhere else in it except inside that update's own right-hand side (`$x += $x` is supported; `$x + $x++`, `$x = $x++` and `$y = ($x = 1) + $x` give **unknown**). Updates are supported only in operands that PHP always evaluates, as each operator's expression rule declares: the right operand of `&&` and `||` runs conditionally, so an update there gives **unknown**, as does an update inside any construct whose rule declares no evaluation order.

### Null and nullable types

A nullable parameter or return type (`?int`, `?bool`, `int|null`) admits `null` and the values of its inner type. `null` can be assigned, returned and compared: `$x === null`, `$x !== null`, and `$x === 5` for a nullable `$x`, are compared exactly, and a function declaring `?int` may return an `int` or `null`, as can a callee receiving them. A possibly null value used where `int` or `bool` is required, as in `$x + 1`, gives **unknown** (`Expected Int, got ?Int.`), since PHP would convert `null` instead of failing; comparisons with values of unrelated types (`$x === true` for an `int`, `$x === null` for an `int`) also give **unknown**. A variable's type must stay the same throughout a loop, so a variable holding `null` before a loop that assigns it an `int` gives **unknown**.

### Presence tests: `isset()`, `empty()` and `??`

`isset($x, ...)`, `empty($x)` and `$x ?? $default` are supported for statically named local variables, and `??` also for any other supported left operand. They read a variable only where its initialization is established: a definitely initialized variable is tested for `null` (and, for `empty()`, falsiness: `0`, `false` or `null`), and a definitely uninitialized one (never assigned, or `unset()`) is absent. A potentially initialized variable, such as one assigned inside a loop and tested after it or in a later iteration, gives **unknown** (`Cannot establish whether $y is initialized.`). The right operand of `??` is evaluated only where the left value is absent or `null`, so it needs to be safe only there; it may not contain assignments or calls, and a read of an undefined variable in it gives **unknown** even where it is not evaluated. The result has the right operand's type when it accepts the left value, as in `?int ?? 0`, otherwise the left value's (`?int ?? null`). In contracts, only parameters and `$result` are initialized; testing any other name gives **unknown**. Array elements and properties are not supported yet.

### Strings

A PHP string is a sequence of bytes, and is modelled as one: lengths and offsets count bytes, so `strlen("é")` is 2 in UTF-8 source and `"é"[0]` is `"\xc3"`; no character encoding is assumed. Supported are literals (escape sequences as PHP decodes them, without interpolation), `string` and `?string` parameters and returns, `===` and `!==`, concatenation with PHP's conversions of operands (an `int` to its decimal digits with a leading `-` when negative, `true` to `"1"`, `false` and `null` to `""`), `.=`, `strlen()`, `str_contains()`, `str_starts_with()` and `str_ends_with()`, `empty()` (`""` and `"0"` are falsy) and reads `$s[$i]` with an `int` offset, negative offsets counting from the end. A read outside the string, which PHP answers with a warning and `""`, is an unsafe operation, so it gives **unknown** unless the offset is proved within bounds. The model assumes every string is shorter than `PHP_INT_MAX` bytes, as memory limits ensure. String comparison with `<`, `>`, `<=` and `>=`, loose comparison, interpolation, offset writes, numeric strings used as numbers or offsets, `mb_*` and other string functions give **unknown**.

### Function calls

A call is verified **modularly**, through the callee's contract, never by inlining its body. It is supported when it certainly invokes a declaration of the same source:

- a top-level function, called by its fully qualified name, by an imported name, or by an unqualified name in a namespace that declares a function of that name (otherwise PHP could fall back to a global function);
- a static method declared in a top-level class, called as `ClassName::method()` or `self::method()`; a `private` or `protected` method only from the same class.

The callee must be annotated and **verified** in the same run; its contract is never trusted otherwise. `SourceVerifier` verifies callees before their callers, and each declaration once. Arguments are evaluated left to right; their count must match the parameters exactly, each must have the parameter's type (`int` or `bool`, no coercion), and named, unpacked or by-reference arguments are unsupported. At the call:

1. the callee's preconditions, with the arguments substituted, must hold (otherwise `Cannot establish callee precondition.`);
2. the result is a fresh value of the callee's return type about which only the callee's postconditions are known.

Each call is a separate abstraction, so `f($x) === f($x)` holds only if `f`'s postconditions determine the result. Because the abstraction may admit results the callee never returns, a postcondition that does not follow from the callee contracts gives **unknown** (`Postconditions do not follow from the callee contracts.`), never disproved. Calls may appear wherever updates may, including nested calls (`f(g($x))`), assignments, conditions and as statements (`check($x);`). Each call spends one exploration step, and instantiated contracts are subject to the same expression limits as the caller.

Unsupported calls give **unknown**: unknown, unannotated, unverified or ambiguously declared callees; recursion, direct or mutual (callees on a call cycle are never verified first); calls inside contracts; calls in the right operand of `&&` and `||`; dynamic, instance, `parent::` and `static::` calls, first-class callables, and callees with default, variadic or by-reference parameters.

Reading a variable that has no value on some reachable path produces **unknown** with a counterexample. Incrementing or compound-assigning such a variable reads it. A read on a path that the precondition and earlier conditions make unreachable is accepted. A read inside a short-circuited operand counts as reached.

Not supported (always **unknown**): reference assignment (`=&`), the null-coalescing assignment `??=`, compound assignments whose operator is unsupported (`.=`, `**=`, bitwise and shift assignments), assignment to array elements, properties, `list()`/`[...]` destructuring, `$this` or superglobals, order-dependent updates as described above, `unset`, `global` and `static` variables.

Unsupported syntax, reachable overflow, uninitialized reads or fallthrough, contracts that may be undefined, inconsistent preconditions, exploration or expression-size limits and undecidable solver queries produce **unknown**, never verified. The message names the property that could not be established. A counterexample is expressed using solver variables prefixed with `v_`. Exit status: 0 all selected contracts verified; 1 at least one disproved; 2 unknown, error or no annotated declarations.

### Loops

A loop is verified through its **invariant** and **measure** (variant), declared in a doc comment directly before the loop. Neither is inferred.

```php
#[Requires('$n >= 0 && $n <= 1000')]
#[Ensures('2 * $result === $n * ($n - 1)')]
function series(int $n): int
{
    $sum = 0;
    /**
     * @invariant 0 <= $i && $i <= $n
     * @invariant 2 * $sum === $i * ($i - 1)
     * @variant $n - $i
     */
    for ($i = 0; $i < $n; $i++) {
        $sum += $i;
    }

    return $sum;
}
```

Each `@invariant` is a Boolean expression and several are conjoined; at most one `@variant`, an `int` expression. An annotation runs to the next tag, across lines; other text and tags are ignored, and a non-doc comment (`/* … */`) declares nothing. Annotations use contract semantics (mathematical integers, `\intdiv(...)`, no updates or calls), but refer to the **current** values of parameters and locals at the loop head; a variable read there must have a value on every path reaching it.

The invariant must hold at the loop head: before each evaluation of the condition for `while` and `for` (after the `for` initializers), and before each execution of the body for `do`-`while`. The loop is analysed once, from an arbitrary head state:

1. **Initialization:** the invariant holds on entry (`Cannot establish loop invariant initialization.`).
2. **Arbitrary iteration:** every variable the loop may change, as the handlers of its condition, step and body declare (including nested loops), gets a fresh value of the same type within the integer range, constrained only by the invariant. Variables it does not change keep their values.
3. **Preservation:** every path back to the head preserves the invariant (`Cannot establish loop invariant preservation.`). Paths back are the end of the body and each `continue`, followed by the `for` step, or by the `do`-`while` condition when it holds.
4. **Termination:** on every such path the measure was non-negative at the head and is strictly smaller now (`Cannot establish termination.`). Without `@variant`, every reachable path back gives this result; a loop that no reachable path re-enters, because every iteration breaks or returns, needs no measure. `break` and `return` need no decrease.
5. **Exit:** after the loop the invariant holds together with the failed condition, including changes the condition made (`while ($i++ < $n)` leaves `$i` incremented), or the state at a `break`.

On every path back to the head each variable that had a value there must still have one of the same type (`Unsupported loop: $x changes from Int to Bool in an iteration.`; removal reads `… to no value …`), and every variable not declared modified must keep its exact value (`… changes without being declared modified …`). A variable first assigned inside the loop has no value at the head, so it cannot be read where the loop is left from the head; it keeps its value on the paths that leave the loop after assigning it: at a `break`, through a `while` or `for` condition that assigns it, or from a `do`-`while` body before its condition. Assign it before the loop to use it at the head. Since the abstraction may admit states the loop never reaches, a postcondition that does not follow from the invariants gives **unknown** (`Postconditions do not follow from the loop invariants.`), never disproved. A `for` condition list evaluates each expression and the last one decides; an empty condition always holds.

`break N` and `continue N` take a positive integer literal no greater than the number of enclosing loops; `continue 2` returns to the outer loop's head and is checked against its invariant and measure. Other levels give **unknown**.

Not supported (always **unknown**): `foreach`, `switch`, `goto`, inferred invariants or measures, lexicographic or other non-integer measures, and loops in functions verified without loop contracts.

## Limits

Exploration is bounded to 2048 steps across all paths, where each statement execution, each assignment, compound assignment or increment, and each call spends one step (a loop body is explored once per path reaching the loop, so nested loops multiply; finding the variables a loop changes visits each statement once per analysis and scans each expression within the node limit); to 4096 syntax nodes per statement or contract expression; and to 64 KiB per compiled expression (its term plus its safety condition, checked for every sub-expression of program code and contracts). Deeply branching, self-amplifying, very long or long-chained expressions therefore produce **unknown**. No analysis of loops other than those described under [Loops](#loops), calls other than those described under [Function calls](#function-calls), arrays, objects, references, instance methods, database state, side effects, dynamic typing, floats or framework internals. A verified result applies only to the specified properties, typed inputs and supported model; it does not establish requirements correctness or compiler/runtime correctness. This initial implementation requires independent validation before production use.

## Development

### Structure

Class names end with their role (`…Rule`, `…Handler`, `…Data`, `…Enum`, `…Policy`, `…Interface`, `…Exception`), and each role has its own folder:

| Path | Contents |
| --- | --- |
| `src/` | Public entry points: `SourceVerifier`, `FunctionVerifier`, `VerificationResult`, `VerificationStatus`, the `Requires`/`Ensures` attributes. |
| `src/Analysis/Compiler/` | `ExpressionCompiler`, `ExpressionRuleInterface` and `EvaluationOrderInterface`; `Rule/` holds one rule per expression kind, `Builtin/` the built-in functions and their registry. |
| `src/Analysis/Call/` | `CallResolverInterface`, through which the analysis obtains callee contracts. |
| `src/Analysis/Loop/` | `LoopContractResolverInterface`, through which the analysis obtains loop invariants and measures. |
| `src/Analysis/Execution/` | `ExecutionEngine`, `ControlFlowExecutor`, `ProofObligationCollector`, and the handler and context interfaces; `Handler/` holds one handler per statement kind, `Loop/` the loop frames and the iteration checks. |
| `src/Analysis/Semantics/` | Integer semantics: bounded for program code, mathematical for contracts. |
| `src/Analysis/Policy/` | Overridable defaults: integer range, analysis limits, which variables count as locals, which function or static method a call certainly invokes. |
| `src/Analysis/{Data,Enum,Exception,Smt}/` | Immutable values, enums, analysis exceptions, and the SMT-LIB term builder. |
| `src/Contract/` | Reading signatures and contract attributes, with `Data/`, `Enum/` and `Policy/` subfolders. |
| `src/Verification/` | Checking the collected proof obligations with the solver; the declarations of a source, verified results and the contract-based call resolver. |
| `src/Solver/` | The solver interface and the Z3 integration. |

### Extending

Defaults are methods, not constants, and every collaborator is passed into its constructor, so behaviour can be changed without editing the package:

- **New statement:** implement `StatementHandlerInterface` and add it by overriding `ExecutionEngine::defaultHandlers()`, or pass a handler list to the constructor. Evaluate expressions through the `ExecutionContextInterface`: `evaluateWithEffects()` applies assignments, increments and calls and returns the updated state with the value; `evaluate()` accepts only expressions without updates or calls, other than calls a rule compiles directly such as built-in functions, and gives **unknown** for others, checking every node before compiling, so a handler cannot silently drop an update even inside an operand a rule does not compile. Both apply the expression node limit, and both reject expressions with other effects (`print`, `include`/`require`, `eval`, `exit`, `throw`, `yield`, shell execution, `clone`) wherever they occur, with `Unsupported side-effecting expression`, so no rule can discard them either.
- **New expression:** implement `ExpressionRuleInterface` and add it through `ExpressionCompiler::defaultRules()` or the constructor. Binary integer operators can extend `AbstractIntegerBinaryRule` and override `operators()`. Compound assignments and increments are compiled through the same rules, so a rule for an operator also defines its compound assignment. An update inside a node is supported only if the node's rule implements `EvaluationOrderInterface` and lists the operand containing it among the operands PHP always evaluates, in evaluation order; a rule for a conditional construct such as `match` or `?:` lists only its condition, or nothing, and updates in its other operands give **unknown**. Rules that do not implement the interface keep working for update-free expressions.
- **Integer width:** override `IntegerModelPolicy::minimum()` and `maximum()` and pass the policy to the `BoundedIntegerSemantics` of the program `ExpressionCompiler`. The engine's program semantics are the single authority: they bound arithmetic results, integer literals and parameter values, so these cannot disagree. As in PHP, a negative literal is a negated positive one, so `-128` is outside a signed 8-bit model just as `-9223372036854775808` is not an `int` literal in 64-bit PHP.
- **Contract semantics:** pass a different `ExpressionCompiler` as `FunctionVerifier`'s contract compiler. A contract expression's safety condition is checked: if a precondition may be undefined for some typed input, or a postcondition may be undefined on some return path, the result is `unknown` (`Cannot establish contract well-definedness.`). With the default mathematical semantics, arithmetic never overflows, but division can still be undefined: a divisor that may be zero, or an inexact `/`. Assignments and increments in a contract give **unknown**.
- **Limits:** construct `AnalysisLimitsPolicy` with other values, or override `maxSteps()`, `maxExpressionNodes()`, `maxTermLength()`, `allowsExpression()` or `allowsExpressions()`, and pass it to the program `ExpressionCompiler` (`limits:`). That compiler is the single authority: the engine takes its step limit from it, and the default contract compiler shares it. A custom contract compiler uses the limits it is constructed with. The arguments of a built-in call must fit in `maxTermLength()` together, which is checked while they are compiled, before the function builds its term.
- **Built-in functions:** implement `BuiltinFunctionInterface` and pass a `BuiltinFunctionRegistry` listing it to the program `ExpressionCompiler` (`builtins:`), or override `BuiltinFunctionRegistry::defaultFunctions()`. The default contract compiler shares the registry, so a built-in is available in program code and contracts alike. `BuiltinFunctionRule` compiles the calls, passing the arguments compiled by `ExpressionCompiler::compileOperands()`. A result that uses an argument more than once should bind it with `SmtBuilder::let()` instead of repeating its term, as `min()` and `max()` do.
- **Call resolution:** `FunctionCallPolicy` decides which function or static method a name-resolved call certainly invokes: `globalFunction()` for built-ins, `declaredFunction()` and `staticMethod()` for declarations of the source. The program `ExpressionCompiler` owns it (`functions:`); the default contract compiler and `FunctionVerifier::scope()` share it. Override it to trust other resolutions.
- **Call semantics:** the engine obtains callee contracts through `CallResolverInterface`, passed to `ExecutionEngine::analyse()`. `FunctionVerifier` supplies a `ContractCallResolver` for the `VerificationScope` it is given; override `FunctionVerifier::callResolver()` to change it. Without a scope, calls of declared functions give **unknown**. Every call form (function, method and static calls, `new` and first-class callables) is an effect of the expression unless a rule other than `CallResultRule`, such as `BuiltinFunctionRule`, compiles it directly. This holds whether or not `CallResultRule` is installed, so a rule that skips an operand never discards a call; without `CallResultRule`, calls that no rule compiles directly give **unknown**.
- **Loops:** loop handlers extend `AbstractLoopHandler`, which checks the invariant and measure through `LoopIteration`; implement `iterate()` for the evaluation order, `repeated()` for the parts executed on every iteration and, if any, `initial()` for expressions evaluated once before the head, as `for` initializers are. `ExecutionContextInterface::loops()` returns the `LoopContext` holding the enclosing loop frames for `break` and `continue`. The engine obtains invariants and measures through `LoopContractResolverInterface`, passed to `ExecutionEngine::analyse()`; `FunctionVerifier` supplies a `ContractLoopResolver` reading them with `LoopContractReader`. Override `FunctionVerifier::loopResolver()`, or `LoopContractReader::invariantTag()` and `variantTag()`, to change them. Without a resolver, loops give **unknown**.
- **Variable effects:** a statement inside a loop must be executed by a handler implementing `VariableEffectsInterface`, whose `modifiedVariables()` lists every variable the statement may assign, remove or retype on paths continuing after it, resolving nested statements and expressions through `ExecutionContextInterface::modifiedBy()` (which asks their registered handlers and, for expressions, the side-effect evaluator's update scan). The default handlers implement it; a handler that changes nothing returns an empty list. A statement whose handler does not implement it makes the loop **unknown**, and a declaration that omits a change is caught at every edge back to the head and gives **unknown**, never a wrong verdict. Declarations are computed once per statement and analysis, and expressions are scanned within the expression node limit.
- **Initialization states:** `SymbolicStateData::initialization()` tells whether a variable is definitely initialized (it has a binding), definitely uninitialized or potentially initialized (`InitializationEnum`). A missing binding alone never proves that a variable does not exist: a state built with the constructor treats every unlisted variable as potentially initialized unless its creator passes the state of unlisted variables, as `SymbolicStateData::entry()` does for a function body, where only the parameters exist. `withoutVariables()` makes variables definitely uninitialized, as `unset()` does, and `withPotential()` potentially initialized. At a loop head, a declared modified variable without a value at entry is potentially initialized, and every edge back to the head must keep each other variable's initialization state; a handler that introduces a variable it does not declare, or returns a state that no longer establishes which variables are uninitialized, makes the loop **unknown**.
- **Types and names:** symbolic values carry a `TypeInterface` (`SortEnum` for `int` and `bool`, `ByteStringType`, `NullableType`, `NullType`), which defines their SMT sort, the domain of typed values (delegating integer ranges to the integer semantics) and which values it accepts by conversion, as a `?int` return type accepts `int` and `null`. Override `TypeMapper::sorts()` or `named()`, `VariablePolicy::nonLocal()` or the `SymbolNamingPolicy` methods.
- **Solver:** implement `Solver`, or extend `Z3Solver` and override `command()`, `script()` or the timeout bounds. A script must contain `SmtBuilder::preamble()`, which declares the datatypes the terms use, before its constants.
- **Wiring:** pass replacements into `FunctionVerifier` and `SourceVerifier`; omitted arguments use the defaults.
- **Ordering:** handlers and rules are tried in list order and the first whose `supports()` accepts the node is used. Prepend an entry to override a built-in, append it to cover nodes the built-ins leave unclaimed, or pass a complete list to replace the defaults. A node no entry supports gives `unknown`.

Tests need a real Z3 executable. Keep unsupported constructs explicit: an unsupported construct must give `unknown`, never `verified`. Add positive, negative and boundary tests for every semantic extension. `tests/ExtensionPointTest.php` shows each extension point in use.

## Docker development

No local PHP, Composer or Z3 installation is required.

```sh
docker compose build
docker compose run --rm phpverify composer install
docker compose run --rm phpverify composer test
docker compose run --rm phpverify php bin/phpverify verify examples/reservation.php
```

Docker is used for development and testing only.

## Versioning and compatibility

PHPVerify follows [Semantic Versioning](https://semver.org/). Annotated Git tags (`vX.Y.Z`) are the only version authority; `composer.json` and the source contain no version. Published versions are never changed.

Before 1.0:

- **Patch** releases contain backward-compatible bug fixes.
- **Minor** releases contain new functionality, deprecations and necessary breaking changes.

From 1.0:

- **Patch** releases contain backward-compatible bug fixes.
- **Minor** releases contain backward-compatible functionality and deprecations.
- **Major** releases contain breaking API changes and removal of deprecated functionality.

Compatibility is preserved wherever practical, even before 1.0. Breaking changes and deprecations are listed in the changelog with a migration path. The following are treated as public and compatibility-relevant:

- the `Requires` and `Ensures` attributes and the meaning of contract expressions;
- `SourceVerifier`, `FunctionVerifier`, `VerificationResult` and `VerificationStatus`;
- the extension points listed under [Extending](#extending), including their interfaces, constructor arguments and overridable default methods;
- verification semantics: which constructs are supported and which results they give;
- the `phpverify` command's arguments, the `PHPVERIFY_Z3` variable and exit statuses.

Verification soundness takes priority over compatibility. If a supported construct was verified unsoundly, the fix is released even when it changes a verified result to unknown or disproved, and the changelog states the impact. Result messages and the human-readable command output are not a stable machine-readable format.

The release procedure is described in [RELEASING.md](RELEASING.md).

## Roadmap

Provisional milestones, not release commitments. Actual versions follow the changes made.

| Version | Scope |
| --- | --- |
| 0.1.0 | Symbolic verification engine |
| 0.2.0 | Extended operators and arithmetic |
| 0.3.0 | Function calls and contract composition |
| 0.4.0 | Loops, invariants and termination (current) |
| 0.5.0 | Arrays, strings and collections |
| 0.6.0 | Objects and instance methods |
| 0.7.0 | Laravel and Symfony integrations |
| 0.8.0 | Automated test generation |
| 0.9.0 | Application state and UI model verification |
| 1.0.0 | Stable, independently validated public API |

## License

[MIT](LICENSE)
