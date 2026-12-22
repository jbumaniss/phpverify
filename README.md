# PHPVerify

Experimental, framework-independent verification of PHP functions against explicit contracts. PHPVerify parses source without executing it and checks symbolic execution paths with Z3.

## Release status

The current release line is **0.2**, an experimental release of the symbolic verification engine with extended integer operators. It verifies the [supported subset](#supported-subset) only and has not been independently validated; do not use it as the only evidence of correctness in production. Changes are listed in [CHANGELOG.md](CHANGELOG.md).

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
composer require --dev jbumaniss/phpverify:^0.2
```

Before 1.0, `^0.2` accepts patch releases of 0.2 only; a new minor release must be required explicitly.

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

Installed as a development dependency, the executable is available at `vendor/bin/phpverify verify <path>`. Use syntactically and semantically valid PHP source (run PHP lint first). Only annotated declarations are checked. Preconditions are assumptions about already-typed arguments, not proofs about callers. Contract strings use PHP expression syntax with mathematical integer arithmetic and `$result` representing the return value.

## Supported subset

Concrete named functions and static methods with `int` or `bool` parameters and return types; literals, parameters, integer addition/subtraction/multiplication/negation, integer division and remainder, integer comparisons, same-type strict equality, Boolean negation and short-circuit operators; return statements and if/elseif/else. Each reachable arithmetic intermediate must remain in the signed 64-bit integer range. No application code is executed.

Integer division follows PHP exactly where the result is an `int` and is never modelled as a float:

| Operation | Result | Unsafe (gives **unknown**) |
| --- | --- | --- |
| `$a / $b` | the quotient, only when the division is exact | `$b === 0` (`DivisionByZeroError`); inexact division (PHP returns a float); `PHP_INT_MIN / -1` (float) |
| `$a % $b` | remainder with the sign of `$a` (`-7 % 3 === -1`, `7 % -3 === 1`) | `$b === 0` (`DivisionByZeroError`) |
| `intdiv($a, $b)` | quotient rounded toward zero | `$b === 0` (`DivisionByZeroError`); `intdiv(PHP_INT_MIN, -1)` (`ArithmeticError`) |

`intdiv()` is recognised only when the call resolves to the global function: `\intdiv(...)`, or `intdiv(...)` in a file without a namespace and without a `use function` import, with two positional arguments. Elsewhere a same-named function could be called instead, so the call gives **unknown**. In contracts, which are not name-resolved, write `\intdiv(...)`. Contracts use mathematical integers, so a division there is undefined only for a zero divisor or, with `/`, an inexact quotient. Division by a symbolic divisor is non-linear arithmetic; the solver may then answer unknown.

Local variables are supported through assignments (`$total = $a + $b;`), compound assignments (`+=`, `-=`, `*=`, `/=`, `%=`) and increment/decrement (`++$x`, `$x++`, `--$x`, `$x--`), as statements or inside expressions and conditions (`$y = $x++;`, `return ($x *= 2) + 1;`, `if (++$x > 3)`, `$a = $b = 0;`), including reassignment of locals and parameters. A prefix operator yields the new value and a postfix operator the previous one. A compound assignment or increment computes its new value with the same operator as the plain expression (`$x *= 2` as `$x * 2`, `$x++` as `$x + 1`), so the same overflow and division rules apply: incrementing `PHP_INT_MAX` gives **unknown**, because PHP turns the variable into a float, even when only the previous value of `$x++` is used. Only `int` variables can be incremented or compound-assigned. Each execution path keeps its own variable values, so an assignment inside one branch never affects a sibling branch. Assigned values are checked for overflow at the assignment, even when the variable is never used afterwards. Contracts always refer to the **original** parameter values; `$result` in a contract is always the return value, even if the body has a local named `$result`; locals cannot be referenced from contracts.

Updates are applied in PHP's evaluation order, but PHP fetches a plain variable operand only when its operator runs, so `$x + $x++` and `($x + 0) + $x++` differ. An expression is therefore supported only when each variable it updates appears nowhere else in it except inside that update's own right-hand side (`$x += $x` is supported; `$x + $x++`, `$x = $x++` and `$y = ($x = 1) + $x` give **unknown**). Updates are supported only in operands that PHP always evaluates, as each operator's expression rule declares: the right operand of `&&` and `||` runs conditionally, so an update there gives **unknown**, as does an update inside any construct whose rule declares no evaluation order.

Reading a variable that has no value on some reachable path produces **unknown** with a counterexample. Incrementing or compound-assigning such a variable reads it. A read on a path that the precondition and earlier conditions make unreachable is accepted. A read inside a short-circuited operand counts as reached.

Not supported (always **unknown**): reference assignment (`=&`), the null-coalescing assignment `??=`, compound assignments whose operator is unsupported (`.=`, `**=`, bitwise and shift assignments), assignment to array elements, properties, `list()`/`[...]` destructuring, `$this` or superglobals, order-dependent updates as described above, `unset`, `global` and `static` variables.

Unsupported syntax, reachable overflow, uninitialized reads or fallthrough, contracts that may be undefined, inconsistent preconditions, exploration or expression-size limits and undecidable solver queries produce **unknown**, never verified. The message names the property that could not be established. A counterexample is expressed using solver variables prefixed with `v_`. Exit status: 0 all selected contracts verified; 1 at least one disproved; 2 unknown, error or no annotated declarations.

## Limits

Exploration is bounded to 2048 steps across all paths, where each statement execution and each assignment, compound assignment or increment spends one step; to 4096 syntax nodes per statement or contract expression; and to 64 KiB per compiled expression (its term plus its safety condition, checked for every sub-expression of program code and contracts). Deeply branching, self-amplifying, very long or long-chained expressions therefore produce **unknown**. No analysis of callers, loops, arbitrary function calls, arrays, objects, references, instance methods, database state, side effects, dynamic typing, floats or framework internals. A verified result applies only to the specified properties, typed inputs and supported model; it does not establish requirements correctness or compiler/runtime correctness. This initial implementation requires independent validation before production use.

## Development

### Structure

Class names end with their role (`…Rule`, `…Handler`, `…Data`, `…Enum`, `…Policy`, `…Interface`, `…Exception`), and each role has its own folder:

| Path | Contents |
| --- | --- |
| `src/` | Public entry points: `SourceVerifier`, `FunctionVerifier`, `VerificationResult`, `VerificationStatus`, the `Requires`/`Ensures` attributes. |
| `src/Analysis/Compiler/` | `ExpressionCompiler`, `ExpressionRuleInterface` and `EvaluationOrderInterface`; `Rule/` holds one rule per expression kind. |
| `src/Analysis/Execution/` | `ExecutionEngine`, `ControlFlowExecutor`, `ProofObligationCollector`, and the handler and context interfaces; `Handler/` holds one handler per statement kind. |
| `src/Analysis/Semantics/` | Integer semantics: bounded for program code, mathematical for contracts. |
| `src/Analysis/Policy/` | Overridable defaults: integer range, analysis limits, which variables count as locals, which global function a call certainly invokes. |
| `src/Analysis/{Data,Enum,Exception,Smt}/` | Immutable values, enums, analysis exceptions, and the SMT-LIB term builder. |
| `src/Contract/` | Reading signatures and contract attributes, with `Data/`, `Enum/` and `Policy/` subfolders. |
| `src/Verification/` | Checking the collected proof obligations with the solver. |
| `src/Solver/` | The solver interface and the Z3 integration. |

### Extending

Defaults are methods, not constants, and every collaborator is passed into its constructor, so behaviour can be changed without editing the package:

- **New statement:** implement `StatementHandlerInterface` and add it by overriding `ExecutionEngine::defaultHandlers()`, or pass a handler list to the constructor. Evaluate expressions through the `ExecutionContextInterface`: `evaluateWithEffects()` applies assignments and increments and returns the updated state with the value; `evaluate()` accepts only expressions without updates and gives **unknown** for others, checking every node before compiling, so a handler cannot silently drop an update even inside an operand a rule does not compile. Both apply the expression node limit.
- **New expression:** implement `ExpressionRuleInterface` and add it through `ExpressionCompiler::defaultRules()` or the constructor. Binary integer operators can extend `AbstractIntegerBinaryRule` and override `operators()`. Compound assignments and increments are compiled through the same rules, so a rule for an operator also defines its compound assignment. An update inside a node is supported only if the node's rule implements `EvaluationOrderInterface` and lists the operand containing it among the operands PHP always evaluates, in evaluation order; a rule for a conditional construct such as `match` or `?:` lists only its condition, or nothing, and updates in its other operands give **unknown**. Rules that do not implement the interface keep working for update-free expressions.
- **Integer width:** override `IntegerModelPolicy::minimum()` and `maximum()` and pass the policy to the `BoundedIntegerSemantics` of the program `ExpressionCompiler`. The engine's program semantics are the single authority: they bound arithmetic results, integer literals and parameter values, so these cannot disagree. As in PHP, a negative literal is a negated positive one, so `-128` is outside a signed 8-bit model just as `-9223372036854775808` is not an `int` literal in 64-bit PHP.
- **Contract semantics:** pass a different `ExpressionCompiler` as `FunctionVerifier`'s contract compiler. A contract expression's safety condition is checked: if a precondition may be undefined for some typed input, or a postcondition may be undefined on some return path, the result is `unknown` (`Cannot establish contract well-definedness.`). With the default mathematical semantics, arithmetic never overflows, but division can still be undefined: a divisor that may be zero, or an inexact `/`. Assignments and increments in a contract give **unknown**.
- **Limits:** construct `AnalysisLimitsPolicy` with other values, or override `maxSteps()`, `maxExpressionNodes()`, `maxTermLength()` or `allowsExpression()`, and pass it to the program `ExpressionCompiler` (`limits:`). That compiler is the single authority: the engine takes its step limit from it, and the default contract compiler shares it. A custom contract compiler uses the limits it is constructed with.
- **Built-in functions:** `FunctionCallPolicy::globalFunction()` decides which global function a name-resolved call certainly invokes; rules recognising built-ins, such as `intdiv()`, take it from the program `ExpressionCompiler` (`functions:`), which the default contract compiler shares. Override it to trust other resolutions.
- **Types and names:** override `TypeMapper::sorts()`, `VariablePolicy::nonLocal()` or the `SymbolNamingPolicy` methods.
- **Solver:** implement `Solver`, or extend `Z3Solver` and override `command()`, `script()` or the timeout bounds.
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
| 0.2.0 | Extended operators and arithmetic (current) |
| 0.3.0 | Function calls and contract composition |
| 0.4.0 | Loops, invariants and termination |
| 0.5.0 | Arrays, strings and collections |
| 0.6.0 | Objects and instance methods |
| 0.7.0 | Laravel and Symfony integrations |
| 0.8.0 | Automated test generation |
| 0.9.0 | Application state and UI model verification |
| 1.0.0 | Stable, independently validated public API |

## License

[MIT](LICENSE)
