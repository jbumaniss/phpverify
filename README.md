# PHPVerify

Experimental, framework-independent verification of PHP functions against explicit contracts. PHPVerify parses source without executing it and checks symbolic execution paths with Z3.

## Requirements

- 64-bit PHP 8.3+
- Composer
- Z3 executable on PATH (or set `PHPVERIFY_Z3`)

```sh
composer install
php bin/phpverify verify examples/reservation.php
composer test
```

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

Concrete named functions and static methods with `int` or `bool` parameters and return types; literals, parameters, integer addition/subtraction/multiplication/negation, integer comparisons, same-type strict equality, Boolean negation and short-circuit operators; return statements and if/elseif/else. Each reachable arithmetic intermediate must remain in the signed 64-bit integer range. No application code is executed.

Local variables are supported through plain assignment statements (`$total = $a + $b;`), including reassignment of locals and parameters. Each execution path keeps its own variable values, so an assignment inside one branch never affects a sibling branch. Assigned values are checked for overflow at the assignment, even when the variable is never used afterwards. Contracts always refer to the **original** parameter values; `$result` in a contract is always the return value, even if the body has a local named `$result`; locals cannot be referenced from contracts.

Reading a variable that has no value on some reachable path produces **unknown** with a counterexample. A read on a path that the precondition and earlier conditions make unreachable is accepted. A read inside a short-circuited operand counts as reached.

Not supported (always **unknown**): compound assignment (`+=`), increment/decrement, reference assignment (`=&`), assignment to array elements, properties, `list()`/`[...]` destructuring, `$this` or superglobals, chained assignment and assignment inside expressions or conditions, `unset`, `global` and `static` variables.

Unsupported syntax, reachable overflow, uninitialized reads or fallthrough, contracts that may be undefined, inconsistent preconditions, exploration or expression-size limits and undecidable solver queries produce **unknown**, never verified. The message names the property that could not be established. A counterexample is expressed using solver variables prefixed with `v_`. Exit status: 0 all selected contracts verified; 1 at least one disproved; 2 unknown, error or no annotated declarations.

## Limits

Exploration is bounded to 2048 statement executions across all paths and to 64 KiB per compiled expression (its term plus its safety condition, checked for every sub-expression of program code and contracts); deeply branching, self-amplifying or very long arithmetic expressions therefore produce **unknown**. No analysis of callers, loops, arbitrary function calls, arrays, objects, references, instance methods, database state, side effects, dynamic typing, floats or framework internals. A verified result applies only to the specified properties, typed inputs and supported model; it does not establish requirements correctness or compiler/runtime correctness. This initial implementation requires independent validation before production use.

## Development

### Structure

Class names end with their role (`…Rule`, `…Handler`, `…Data`, `…Enum`, `…Policy`, `…Interface`, `…Exception`), and each role has its own folder:

| Path | Contents |
| --- | --- |
| `src/` | Public entry points: `SourceVerifier`, `FunctionVerifier`, `VerificationResult`, `VerificationStatus`, the `Requires`/`Ensures` attributes. |
| `src/Analysis/Compiler/` | `ExpressionCompiler` and `ExpressionRuleInterface`; `Rule/` holds one rule per expression kind. |
| `src/Analysis/Execution/` | `ExecutionEngine`, `ControlFlowExecutor`, `ProofObligationCollector`, and the handler and context interfaces; `Handler/` holds one handler per statement kind. |
| `src/Analysis/Semantics/` | Integer semantics: bounded for program code, mathematical for contracts. |
| `src/Analysis/Policy/` | Overridable defaults: integer range, exploration limits, which variables count as locals. |
| `src/Analysis/{Data,Enum,Exception,Smt}/` | Immutable values, enums, analysis exceptions, and the SMT-LIB term builder. |
| `src/Contract/` | Reading signatures and contract attributes, with `Data/`, `Enum/` and `Policy/` subfolders. |
| `src/Verification/` | Checking the collected proof obligations with the solver. |
| `src/Solver/` | The solver interface and the Z3 integration. |

### Extending

Defaults are methods, not constants, and every collaborator is passed into its constructor, so behaviour can be changed without editing the package:

- **New statement:** implement `StatementHandlerInterface` and add it by overriding `ExecutionEngine::defaultHandlers()`, or pass a handler list to the constructor.
- **New expression:** implement `ExpressionRuleInterface` and add it through `ExpressionCompiler::defaultRules()` or the constructor. Binary integer operators can extend `AbstractIntegerBinaryRule` and override `operators()`.
- **Integer width:** override `IntegerModelPolicy::minimum()` and `maximum()` and pass the policy to the `BoundedIntegerSemantics` of the program `ExpressionCompiler`. The engine's program semantics are the single authority: they bound arithmetic results, integer literals and parameter values, so these cannot disagree. As in PHP, a negative literal is a negated positive one, so `-128` is outside a signed 8-bit model just as `-9223372036854775808` is not an `int` literal in 64-bit PHP.
- **Contract semantics:** pass a different `ExpressionCompiler` as `FunctionVerifier`'s contract compiler. A contract expression's safety condition is checked: if a precondition may be undefined for some typed input, or a postcondition may be undefined on some return path, the result is `unknown` (`Cannot establish contract well-definedness.`). With the default mathematical semantics, the built-in contract expressions are always well-defined.
- **Limits:** construct `AnalysisLimitsPolicy` with other values, or override `maxSteps()`, `maxTermLength()` or `allowsExpression()`, and pass it to the program `ExpressionCompiler` (`limits:`). That compiler is the single authority: the engine takes its step limit from it, and the default contract compiler shares it. A custom contract compiler uses the limits it is constructed with.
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

## License

[MIT](LICENSE)
