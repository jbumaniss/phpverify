# PHPVerify

Experimental, framework-independent verification of PHP functions against explicit contracts. PHPVerify parses source without executing it and checks symbolic execution paths with Z3.

## Release status

The current release line is **0.10**, an experimental release of the symbolic verification engine that adds enums and PHPUnit tests generated from verified contracts to the verification of functions and final classes across the files of a project. It verifies the [supported subset](#supported-subset) only and has not been independently validated; do not use it as the only evidence of correctness in production. Changes are listed in [CHANGELOG.md](CHANGELOG.md).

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
composer require --dev jbumaniss/phpverify:^0.10
```

Before 1.0, `^0.10` accepts patch releases of 0.10 only; a new minor release must be required explicitly.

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

Installed as a development dependency, the executable is available at `vendor/bin/phpverify` (see [Running](#running)). Use syntactically and semantically valid PHP source (run PHP lint first). Only annotated declarations are checked. Preconditions are assumptions about already-typed arguments; a call from another annotated declaration of the analysed files must establish them (see [Function calls](#function-calls)). Contract strings use PHP expression syntax with mathematical integer arithmetic and `$result` representing the return value.

## Running

```sh
vendor/bin/phpverify verify [--config=FILE] [--exclude=PATH]... [--format=text|json] [--] [<file-or-directory>...]
```

Named files are read whatever their extension; directories are searched for `.php` files in name order, without following links. An exclusion names a file or directory, whose contents are then excluded too; `*` and `?` match within one path segment. A path starting with `-` follows `--`.

**Configuration.** `phpverify.json` in the current directory, or the file named by `--config`, sets the defaults for every way of running PHPVerify. Its paths are relative to the file itself:

```json
{
    "paths": ["src", "app/Domain"],
    "exclude": ["src/Legacy", "src/*/Generated"]
}
```

Paths given on the command line replace the configured ones; `--exclude` adds to the configured exclusions. Unknown keys are errors. The solver is chosen by the `PHPVERIFY_Z3` environment variable only.

**Reports.** The text report writes one line per annotated declaration (`file:line name [status] message`), with the line of an unsupported statement where one is known, and problems to the error output. `--format=json` writes one document, also when the run fails:

| Field | Contents |
| --- | --- |
| `version` | `1`; raised when a field is removed or changes meaning. New fields may be added. |
| `status`, `exitCode` | Outcome of the run: `verified` 0, `disproved` 1, `unknown` 2. |
| `summary` | Number of `files`, `declarations`, `verified`, `disproved` and `unknown`. |
| `results` | For each declaration: `file`, `line`, `declaration` (`Class::method` or function), `class`, `name`, `status`, `message`, `causeLine` and `counterexample`. |
| `problems` | `file` (or `null`) and `message` of whatever could not be read, parsed or configured. |

Exit status: 0 when every selected contract is verified; 1 when at least one is disproved; 2 when anything is unknown, a problem occurred or nothing annotated was found. An excluded, unreadable or unparsable file never counts as verified: declarations that need it become unknown.

### Several files

All selected files are verified as one project: contracts, constructors and methods declared in one file can be used in another. Each file is parsed on its own, so its namespace, imports and `strict_types` apply to it alone, and no application code is executed or autoloaded. See [`examples/shop`](examples/shop/src) for DTOs, a pricing service and order state transitions spread over files.

- Callees are verified before their callers across files. Recursion through several files gives **unknown**, as within one file.
- A function or class declared in more than one selected file, conditionally or not, is ambiguous: its own contract is checked, but no use of it is resolved.
- An unqualified call in a namespace is not resolved to a function that only another file declares, since PHP falls back to a global function when that file is not loaded. Import it with `use function` or write its fully qualified name.
- A name no selected file declares, such as a class of a dependency, gives **unknown**.

The result assumes that the declarations found are the ones the application loads: other files must not declare the same names, and `class_alias()` is not modelled. Results are reported per file through `SourceVerifier::verifyProject()`; `SourceVerifier::verify()` still analyses one source on its own. Memory grows with the project (40 to 75 MB for 2,000 small files, depending on their contents), so very large selections may need a higher `memory_limit`.

### Generated tests

```sh
vendor/bin/phpverify generate-tests [--check] [--overwrite=FILE]... [--config=FILE] [--exclude=PATH]... [--format=text|json] [--] [<file-or-directory>...]
```

`generate-tests` verifies the selected files and writes ordinary PHPUnit tests with data providers for the verified declarations. `phpverify.json` names where they go; the namespace of the source is repeated below both:

```json
{
    "paths": ["src"],
    "tests": {"path": "tests/Contract", "namespace": "Tests\\Contract"}
}
```

**The tests sample verified contracts; they are not a proof.** A proof covers every input of the supported model, the tests call the real code with a few. They show that the running program agrees with its contracts, and fail when a later change breaks one of the sampled outcomes. Inputs are chosen from the paths of the symbolic analysis, which abstracts calls and loops, so they claim no coverage of runtime paths.

**Inputs** are chosen in a fixed order: one for each symbolic path that returns or throws where one is found, then boundary values of one parameter at a time (0, 1, -1, the integer limits, empty strings and arrays, `null`, every enum case, and literals of the function and its contracts with their neighbours). Every input satisfies the preconditions. Objects are created only with a public constructor that is itself verified, certainly returns for the chosen arguments and determines the value of every property. A class without such a constructor is reported; no state is ever fabricated.

**Object states.** Further states are reached as an application reaches them: by calling verified public methods whose `#[Modifies]` permits a change of `$this`, such as `new Order()`, then `add($item)`, then `confirm()`. The test makes these calls on the real object before it calls the method under test; a call that fails there fails that test and never counts as the expected exception. Each call must satisfy its preconditions and invariants and is proven to return, and each state is established completely, including which properties hold the same object, before the next call. A sequence for which this fails is not used, and the reason is reported. States with equal values and the same aliasing are used once.

The search is a bounded sample and claims no coverage of the reachable states. By default it makes at most 3 calls, reaches 16 states per class (shared among the sequence lengths) and tries 3 argument lists per method and state, with at most 600 solver queries per declaration for all of them; what was left out is reported. Objects given to constructors and to these calls are used as constructed, without calls of their own, and a state that holds an object created inside a method is not established. All queries for one declaration stop after 60 seconds. These bounds belong to `GenerationLimitsPolicy`; see [Extending](#extending).

**Expected outcomes** are never obtained by running the code or evaluating a contract in PHP. A result is asserted only where the solver shows that the contract *and* every path of the function allow exactly one value for that input; an exception only where no path returns and all throw the same declared class. Whether an input returns or throws follows from the verified paths, not from the contract alone. Otherwise the input is skipped and the reason reported: `$result >= 0` alone, for example, determines no result. An input with an integer beyond 10,000 is also skipped where the function, a function it calls, or a constructor or method that prepares the input has a `while`, `do` or `for` loop, which might otherwise run practically forever. This is a heuristic, not a guarantee: smaller integers can still make nested loops run long. Results of type `int`, `bool`, `string`, enums, arrays of them and `null` are compared with `assertSame()`; objects and the effects of `void` methods and constructors are not.

**Files.** Each class gets `<Class>ContractTest`, each function `<Name>FunctionContractTest`. A generated file states its source and carries a checksum, by which the command recognizes its own unedited files:

- Handwritten files and generated files edited since are never changed; `--overwrite=FILE` replaces exactly the named one. Exclude the directory from code formatters, whose changes count as edits.
- Nothing is written when a source cannot be read or parsed.
- Generated files whose declarations are gone or no longer give tests are reported as obsolete, not deleted.
- Tests are not removed only because their outcomes were not established this time: the declaration is no longer verified, or the solver did not decide a query or reached a limit. If nothing else differs, the file is kept and reported as retained. If the update would also change something else, it is reported as undecided and kept until `--overwrite` names it. Retained tests are those of an earlier run and may no longer match the contracts, so `--check` does not accept them as current; running them shows whether the code still agrees.
- `--check` writes nothing and reports what is missing, outdated, undecided, edited, retained or obsolete.

Exit status: 0 when all files are as generated, or retained by a run that generates; 1 when some are not, or when `--check` finds a retained file, which it cannot confirm to be current; 2 when a file cannot be read, parsed or written, or the configuration is invalid. A declaration that is not verified gets no tests, which is reported but does not change the exit status; use `verify` to enforce verification. Output is reproducible for the same source and solver. A query the solver does not decide within two seconds is skipped, so another Z3 version or a much slower machine can select other inputs; existing tests are then retained, and `--check` fails until a run decides them. PHPUnit 10 or later must be installed by the project, and the tested code must be autoloadable.

### Laravel

The `phpverify:verify` Artisan command takes the options of the standalone command and uses the same runner, `phpverify.json` and reports. Paths are relative to the application's base directory. The package is not auto-discovered; register it for the environments that need it in `App\Providers\AppServiceProvider`:

```php
use PHPVerify\Bridge\Laravel\PHPVerifyServiceProvider;

public function register(): void
{
    if ($this->app->environment('local', 'testing') && class_exists(PHPVerifyServiceProvider::class)) {
        $this->app->register(PHPVerifyServiceProvider::class);
    }
}
```

```sh
php artisan phpverify:verify app/Domain
php artisan phpverify:generate-tests app/Domain
```

### Symfony

Enable the bundle for development and testing in `config/bundles.php`; the command then works as in Laravel, relative to the project directory:

```php
return [
    // ...
    PHPVerify\Bridge\Symfony\PHPVerifyBundle::class => ['dev' => true, 'test' => true],
];
```

```sh
php bin/console phpverify:verify src/Domain
php bin/console phpverify:generate-tests src/Domain
```

`PHPVERIFY_Z3` must be set in the process environment: Symfony's `.env` files do not set it for `getenv()`.

### Framework compatibility

| Framework | Tested with |
| --- | --- |
| Laravel 12, 13 | PHP 8.3, 8.4 |
| Symfony 6.4, 7.4 | PHP 8.3, 8.4 |
| Symfony 8.2 | PHP 8.4 |

The integrations are optional: the package requires no framework, and the standalone command needs neither an application boot nor a database. Install PHPVerify with `--dev`. With the registrations above, `composer install --no-dev` leaves an application that runs without PHPVerify; annotated code keeps working because PHP does not load attribute classes until they are read by reflection. As with any development bundle, run Symfony with `APP_ENV=prod` in that case.

Frameworks establish no facts: Laravel validation rules and Symfony constraints are not assumed to have been enforced, and framework classes are outside the analysed source. State what a declaration needs with `#[Requires]`, and check it where the data enters.

## Supported subset

Concrete named functions, static methods and instance methods with `int`, `bool`, `string`, `array`, enum or final class parameters and return types, optionally nullable (`?int`, `int|null`), or the return type `void`, where an array declares its element type in PHPDoc (see [Arrays](#arrays)) and classes are declared in the source (see [Objects](#objects)); literals, `null`, `isset()`, `empty()` and `??` of local variables, parameters, integer addition/subtraction/multiplication/negation, integer division and remainder, string literals without interpolation, concatenation (`.` and `.=`), string offsets (`$s[$i]`), array literals, element reads, writes, appends and `unset()`, the built-in functions `intdiv()`, `abs()`, `min()`, `max()`, `strlen()`, `str_contains()`, `str_starts_with()`, `str_ends_with()`, `count()`, `array_key_exists()`, `key_exists()` and `array_is_list()`, integer comparisons, strict equality of values of the same type or of a nullable type with `null` or its inner type, Boolean negation; `&&`, `||`, `??`, ternaries, `match` and supported loose comparisons `==` and `!=` (see [Conditional evaluation](#conditional-evaluation)); calls of annotated functions, static and instance methods of the analysed files, default parameter values, `new`, property reads and writes; return statements, `unset()` of local variables, if/elseif/else, `switch`, and `while`, `for`, `do`-`while` and `foreach` loops with `break` and `continue`, verified through declared invariants and termination measures (see [Loops](#loops)); `throw` statements and expressions, `try`, `catch` and `finally` (see [Exceptions](#exceptions)). A `void` function has no `$result`, and its call has no value: it only counts as false where a truth value is needed, as in `$x > 0 && save();`. Each reachable arithmetic intermediate must remain in the signed 64-bit integer range. No application code is executed.

Integer division follows PHP exactly where the result is an `int` and is never modelled as a float:

| Operation | Result | Unsafe (gives **unknown**) |
| --- | --- | --- |
| `$a / $b` | the quotient, only when the division is exact | `$b === 0` (`DivisionByZeroError`); inexact division (PHP returns a float); `PHP_INT_MIN / -1` (float) |
| `$a % $b` | remainder with the sign of `$a` (`-7 % 3 === -1`, `7 % -3 === 1`) | `$b === 0` (`DivisionByZeroError`) |
| `intdiv($a, $b)` | quotient rounded toward zero | `$b === 0` (`DivisionByZeroError`); `intdiv(PHP_INT_MIN, -1)` (`ArithmeticError`) |

Built-in functions are recognised only when the call resolves to the global function: `\intdiv(...)`, or `intdiv(...)` in a file without a namespace and without a `use function` import, with plain positional arguments. Elsewhere a same-named function could be called instead, so the call gives **unknown** unless it resolves to a function declared in the source. In contracts, which are not name-resolved, write `\intdiv(...)`, `\abs(...)`, `\min(...)` and `\max(...)`. `abs($a)` takes one `int` and is unsafe for `PHP_INT_MIN` (PHP returns a float); `min()` and `max()` take two or more `int` arguments. Contracts use mathematical integers, so a division there is undefined only for a zero divisor or, with `/`, an inexact quotient. Division by a symbolic divisor is non-linear arithmetic; the solver may then answer unknown.

Local variables are supported through assignments (`$total = $a + $b;`), compound assignments (`+=`, `-=`, `*=`, `/=`, `%=`) and increment/decrement (`++$x`, `$x++`, `--$x`, `$x--`), as statements or inside expressions and conditions (`$y = $x++;`, `return ($x *= 2) + 1;`, `if (++$x > 3)`, `$a = $b = 0;`), including reassignment of locals and parameters. A prefix operator yields the new value and a postfix operator the previous one. A compound assignment or increment computes its new value with the same operator as the plain expression (`$x *= 2` as `$x * 2`, `$x++` as `$x + 1`), so the same overflow and division rules apply: incrementing `PHP_INT_MAX` gives **unknown**, because PHP turns the variable into a float, even when only the previous value of `$x++` is used. Only `int` variables can be incremented or compound-assigned. Each execution path keeps its own variable values, so an assignment inside one branch never affects a sibling branch. Assigned values are checked for overflow at the assignment, even when the variable is never used afterwards. Contracts always refer to the **original** parameter values; `$result` in a contract is always the return value, even if the body has a local named `$result`; locals cannot be referenced from contracts.

Updates are applied in PHP's evaluation order, but PHP fetches a plain variable operand only when its operator runs, so `$x + $x++` and `($x + 0) + $x++` differ. An expression is therefore supported only when each variable it updates appears nowhere else in it except inside that update's own right-hand side (`$x += $x` is supported; `$x + $x++`, `$x = $x++` and `$y = ($x = 1) + $x` give **unknown**). A conditional expression completes the operands that decide before it evaluates an outcome, so `($y = $x) > 0 && $y < 5` is supported. An update inside a construct whose rule does not declare how that operand is evaluated gives **unknown**. Property reads, unlike plain variables, happen when their operand is evaluated: in `$a->balance + $a->reset()` and `f($a->balance, $a->reset())` the balance is read before the call, and the analysis keeps the value read then. The offsets of an assigned element are evaluated before the assigned expression, the object whose property is assigned after it, as in PHP.

### Null and nullable types

A nullable parameter or return type (`?int`, `?bool`, `int|null`) admits `null` and the values of its inner type. `null` can be assigned, returned and compared: `$x === null`, `$x !== null`, and `$x === 5` for a nullable `$x`, are compared exactly, and a function declaring `?int` may return an `int` or `null`, as can a callee receiving them. A possibly null value used where `int` or `bool` is required, as in `$x + 1`, gives **unknown** (`Expected Int, got ?Int.`), since PHP would convert `null` instead of failing; comparisons with values of unrelated types (`$x === true` for an `int`, `$x === null` for an `int`) also give **unknown**. A variable's type must stay the same throughout a loop, so a variable holding `null` before a loop that assigns it an `int` gives **unknown**.

### Conditional evaluation

`&&`, `||`, `$a ?? $b`, `$condition ? $a : $b`, `$value ?: $fallback`, `match` and `throw` expressions follow PHP: operands are evaluated in order, each at most once, and an operand PHP skips produces no effect, exception, precondition, safety condition or read of an undefined variable. Operands may contain assignments and calls, and each branch then continues on a path of its own; without effects the whole expression becomes one term.

- **Conditions** of these operators may have any supported type and are tested by PHP's truthiness (`0`, `""`, `"0"`, `null` and `[]` are false). `if`, `!` and loop conditions still require a `bool`.
- **Types:** without effects, the outcomes need a common type: one type accepting all values, or its nullable variant (`$x > 0 ? $x : null` is `?int`). A nullable value that `??` or `?:` selects has its non-null type.
- **`match`** compares by `===`. Without a `default` arm, a value that no condition equals throws `\UnhandledMatchError`, which must be caught, permitted by `#[Throws]` or impossible: an exhaustive `match` needs no `default`. In contracts, a `match` needs a `default` arm.
- **`throw`** in an expression behaves as the statement and gives no value: `$x ?? throw new Missing()`.
- **`switch`** compares by `==`, evaluates case conditions in order until one equals the subject, and enters `default` only when none does, wherever it is written. Cases fall through. `break` and `continue` both leave the `switch`, which counts as a level: `continue 2` continues the loop around it.

Loose comparison is supported where PHP's result needs no conversion between numbers and strings:

| Operands of `==` | Compared |
| --- | --- |
| `int` and `int` | by value |
| `bool` and any type with a truth value | by truth |
| `null` and `int`, `null`, array or object | equal when the other value is falsy |
| `null` and `string` | equal only to `""` |
| `string` and a literal that is not a numeric string | as `===` |
| a nullable operand | `null` and the inner type separately |

Everything else gives **unknown** (`Unsupported loose comparison of Int and String.`), including two strings that may both be numeric. So do an update of a variable used elsewhere among the operands that decide, such as a `match` or `switch` subject changed by a condition; `??=`; and a property assignment inside a larger expression.

### Presence tests: `isset()`, `empty()` and `??`

`isset($x, ...)`, `empty($x)` and `$x ?? $default` are supported for statically named local variables, and `??` also for any other supported left operand. They read a variable only where its initialization is established: a definitely initialized variable is tested for `null` (and, for `empty()`, falsiness: `0`, `false` or `null`), and a definitely uninitialized one (never assigned, or `unset()`) is absent. A potentially initialized variable, such as one assigned inside a loop and tested after it or in a later iteration, gives **unknown** (`Cannot establish whether $y is initialized.`). The right operand of `??` is evaluated only where the left value is absent or `null`, so it needs to be safe only there; see [Conditional evaluation](#conditional-evaluation) for effects in it and the type of the result. An uninitialized property on the left is an unsafe read, not an absent value. In contracts, only parameters and `$result` are initialized; testing any other name gives **unknown**. Array elements are supported (see [Arrays](#arrays)); properties are not. PHP evaluates every offset of a tested element, even where its container does not exist, so the offsets must be safe: `isset($missing[intdiv(1, $x)])` needs `$x !== 0`. `isset()` with several arguments stops at the first one that is not set, so an argument's offsets need to be safe only where the earlier arguments are set. A tested element of a nullable array (`?array`) gives **unknown**.

### Strings

A PHP string is a sequence of bytes, and is modelled as one: lengths and offsets count bytes, so `strlen("é")` is 2 in UTF-8 source and `"é"[0]` is `"\xc3"`; no character encoding is assumed. Supported are literals (escape sequences as PHP decodes them, without interpolation), `string` and `?string` parameters and returns, `===` and `!==`, concatenation with PHP's conversions of operands (an `int` to its decimal digits with a leading `-` when negative, `true` to `"1"`, `false` and `null` to `""`), `.=`, `strlen()`, `str_contains()`, `str_starts_with()` and `str_ends_with()`, `empty()` (`""` and `"0"` are falsy) and reads `$s[$i]` with an `int` offset, negative offsets counting from the end. A read outside the string, which PHP answers with a warning and `""`, is an unsafe operation, so it gives **unknown** unless the offset is proved within bounds. The model assumes every string is shorter than `PHP_INT_MAX` bytes, as memory limits ensure. String comparison with `<`, `>`, `<=` and `>=`, loose comparison, interpolation, offset writes, numeric strings used as numbers or offsets, `mb_*` and other string functions give **unknown**.

### Arrays

A PHP array is an ordered map, and is modelled as one, not as a list: each array has its keys in insertion order, a value per key and PHP's next free element. Keys follow PHP's conversion: an `int` key stays an `int`, a string that is a canonical decimal `int` within the 64-bit range (`"7"`, `"-3"`, but not `"07"`, `"-0"`, `"+1"`, `" 1"` or `"9223372036854775808"`) becomes that `int`, and any other string stays a string; `bool`, `null` and other offsets give **unknown**. Writing an existing key replaces its value in place, a new key is appended at the end, and `$a[] = $v` uses the next free element: one more than the largest `int` key ever inserted, or `0` before any, never reusing keys freed by `unset()` (PHP 8.3). An append when that key is taken, as after `PHP_INT_MAX`, is unsafe and gives **unknown**. `unset($a[$k])` removes an entry and keeps the order of the others. Arrays are values: assigning an array copies it.

Supported are array literals with optional keys (`[1, 2]`, `["a" => 1, 5 => 2]`, duplicate keys replacing earlier ones), element reads `$a[$k]`, nested reads and writes (`$a[0][] = 9`), writes, compound assignments and increments of elements, appends, `unset()` of direct elements (the offset is evaluated first; unsetting an element of `null` has no effect, of an undefined variable makes PHP warn and is reported as a read of an undefined variable, and of a potentially initialized variable gives **unknown**), `isset()`, `empty()` and `??` of elements at any depth, `===` and `!==` (same keys in the same order with identical values), `empty()` of arrays, `count()`, `array_key_exists()`, `key_exists()` and `array_is_list()`. Writing an element of an undefined or `null` variable creates the array, as PHP does. A read of a key that may be missing, which PHP answers with a warning and `null`, is unsafe, so it gives **unknown** unless the key is proved present; so does a write below a missing element. All elements of an array have one type, which may be nullable (`[1, null]` is `array<?int>`); mixing other types, as in `[1, "x"]`, gives **unknown**, as do references, spreads, list destructuring, `foreach` by reference, array functions other than those above, array-to-string conversion and identity between arrays of different element types.

A native `array` or `?array` parameter or return type needs a PHPDoc type giving its elements (`@param list<int> $items`, `@return array<string, int>`), otherwise the result is **unknown**. The restricted PHPDoc language supports `int`, `bool`, `string`, `int|string` and its synonym `array-key`, `?T`, `T|null`, `list<T>`, `non-empty-list<T>`, `array<T>`, `array<K, T>` and `non-empty-array<K, T>` with `K` one of `int`, `string`, `int|string` and `array-key`; other types give **unknown**. `int|string` and `array-key` declare any `int` or string value, not a stored key: an element declared `int|string` may be `"5"`, which is not identical to `5`, `"0"` is falsy, and used as an offset the value goes through PHP's key conversion, so `"5"` addresses the key `5`. `list`, `non-empty` and key types are refinements, not types, since operations can break them: a parameter's refinements are assumed by the function and become part of the precondition callers must establish, and a `@return` declaration's refinements become part of the postcondition, checked on every return and assumed by callers. Element refinements, as in `list<list<int>>`, are neither assumed nor checked. A statement's `@var` declares the type of the variable it assigns, as in `/** @var list<int> $out */ $out = [];`, so that a variable starting as `[]` can receive elements in a loop; only the type is used, refinements are neither assumed nor checked, and a value the type does not accept gives **unknown**. In contracts, write `\count()`, `\array_key_exists()` and `\array_is_list()`; element reads there must be well-defined, so `$result[0]` needs `\count($result) > 0` or a refinement implying it.

The reserved contract function `\PHPVerify\nextKey($array)` gives the key `$array[] = ...` would use, computed by the same append semantics as the program: PHP's next free element, or 0 before any `int` key. It names this candidate key only and does not guarantee that an append succeeds: when the key is taken, as after `PHP_INT_MAX`, the append is unsafe. A list keeps no record of it, and `unset()` leaves it above the count, so a loop building a list with `$out[] = ...` states it to keep the list a list: `@invariant \array_is_list($out) && \PHPVerify\nextKey($out) === \count($out)`. Like `\PHPVerify\position()`, it exists only in contracts.

### Function calls

A call is verified **modularly**, through the callee's contract, never by inlining its body. It is supported when it certainly invokes a declaration of the analysed files:

- a top-level function, called by its fully qualified name, by an imported name, or by an unqualified name in a namespace that declares a function of that name in the same file (otherwise PHP could fall back to a global function);
- a static method declared in a top-level class, called as `ClassName::method()` or `self::method()`; a `private` or `protected` method only from the same class;
- an instance method of a final class of the source, called on a receiver of that declared type (see [Objects](#objects)).

The callee must be annotated and **verified** in the same run; its contract is never trusted otherwise. `SourceVerifier` verifies callees before their callers, and each declaration once. Arguments are evaluated left to right; there must be one for every parameter without a default and none beyond the parameters, each must have the parameter's type (no coercion), and named, unpacked or by-reference arguments are unsupported. At the call:

1. the callee's preconditions, with the arguments substituted, must hold (otherwise `Cannot establish callee precondition.`);
2. the result is a fresh value of the callee's return type about which only the callee's postconditions are known.

**Default values.** An omitted argument takes the parameter's default, to which the callee's preconditions apply as to any argument. A default is an expression of literals and supported operators, such as `-5`, `60 * 60`, `'a' . 'b'` or `[1, 2]`, evaluated with the semantics of program code; property defaults follow the same rule. The declaration gives **unknown** when a default uses a constant, `new` or a call, may overflow or fail, or has another type, including `null` for a type not declared nullable. A default before a required parameter is never used, as in PHP. A declaration is verified for every value its precondition allows, not only for its defaults.

Each call is a separate abstraction, so `f($x) === f($x)` holds only if `f`'s postconditions determine the result. Because the abstraction may admit results the callee never returns, a postcondition that does not follow from the callee contracts gives **unknown** (`Postconditions do not follow from the callee contracts.`), never disproved. Calls may appear wherever updates may, including nested calls (`f(g($x))`), assignments, conditions and as statements (`check($x);`). Each call spends one exploration step, and instantiated contracts are subject to the same expression limits as the caller.

Unsupported calls give **unknown**: unknown, unannotated, unverified or ambiguously declared callees; recursion, direct or mutual (callees on a call cycle are never verified first); calls inside contracts; dynamic, `parent::` and `static::` calls, instance calls on receivers whose class is not a supported final class, first-class callables, and callees with variadic or by-reference parameters.

Reading a variable that has no value on some reachable path produces **unknown** with a counterexample. Incrementing or compound-assigning such a variable reads it. A read on a path that the precondition and earlier conditions make unreachable is accepted. A read inside a short-circuited operand counts as reached.

Not supported (always **unknown**): reference assignment (`=&`), the null-coalescing assignment `??=`, compound assignments whose operator is unsupported (`**=`, bitwise and shift assignments), `list()`/`[...]` destructuring, superglobals, order-dependent updates as described above, `global` and `static` variables.

Unsupported syntax, reachable overflow, uninitialized reads or fallthrough, contracts that may be undefined, inconsistent preconditions, exploration or expression-size limits and undecidable solver queries produce **unknown**, never verified. The message names the property that could not be established. A counterexample is expressed using solver variables prefixed with `v_`. Exit statuses are listed under [Running](#running).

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

`break N` and `continue N` take a positive integer literal no greater than the number of enclosing loops and `switch` statements; `continue 2` returns to the outer loop's head and is checked against its invariant and measure. Other levels give **unknown**.

#### `foreach`

`foreach ($array as $value)` and `foreach ($array as $key => $value)` iterate by value over an array, with distinct local variables as targets. As in PHP, the array is evaluated once and the loop iterates over that copy in insertion order: changing or reassigning the variable inside the body changes neither the entries visited nor their number. The invariant holds before each entry is visited; the reserved contract function `\PHPVerify\position()` gives the number of entries already visited there, from 0 up to the count, and refers to the innermost `foreach`. Array keys do not measure progress, since they need not be 0, 1, … in order.

```php
/** @param list<int> $prices */
#[Requires('\count($prices) <= 1000')]
#[Ensures('$result === \count($prices)')]
function countAll(array $prices): int
{
    $n = 0;
    /** @invariant $n === \PHPVerify\position() */
    foreach ($prices as $price) {
        $n++;
    }

    return $n;
}
```

A `foreach` terminates without `@variant`: the entries not yet visited decrease. A declared measure is checked instead. Building an array in the loop typically needs `@var` on its initialization and `\PHPVerify\nextKey()` in the invariant (see [Arrays](#arrays)). The value variable has the array's element type; the key variable has the type `array-key`, an `int` or a string as PHP stores keys, so `$key === 7` and `$key === "x"` are compared exactly (the key `"7"` is the `int` 7), `$array[$key]` and `"" . $key` work, keys can be stored in an array declared `list<int|string>` or `list<array-key>` (`@var`), where they keep their `int` or string value, and arithmetic on a key gives **unknown**. After the loop the key and value variables are potentially initialized unless they had a value of the same type before it. `\PHPVerify\position()` is reserved for `foreach` invariants: elsewhere in contracts, and anywhere in program code, it gives **unknown**. `foreach` over other values, by reference, with list destructuring or with the same variable as key and value gives **unknown**.

Not supported (always **unknown**): `goto`, inferred invariants or measures, lexicographic or other non-integer measures, and loops in functions verified without loop contracts.

### Enums

```php
enum Status: string
{
    case Draft = 'draft';
    case Paid = 'paid';

    #[Ensures('$result === ($this === \Shop\Status::Paid)')]
    public function isFinal(): bool
    {
        return match ($this) {
            self::Draft => false,
            self::Paid => true,
        };
    }
}
```

Unit and backed enums declared in the source are types of their own with exactly the declared cases; they are neither objects with state nor integers. They are supported as parameters, return values, properties and array elements (`list<\Shop\Status>`), also nullable and across files. Supported are cases, `===` and `!==`, `match` (exhaustive without `default` when it names every case), `->name`, `->value`, `cases()` in declaration order, `from()`, which throws `ValueError` for a value of no case, `tryFrom()`, which returns `null` for it, and static and instance methods with contracts, including those of implemented [interfaces](#interfaces).

In contracts and PHPDoc, write enum names fully qualified; `self` and `static` are rejected there. A counterexample shows a case as its position in the declaration, starting at 0.

Always **unknown**: enums using traits, constants other than cases, `Status::class`, comparisons with `<` or loosely with Booleans, comparing an enum with a scalar or values of two different nullable enum types, `$status?->value`, `isset($status->value)`, `from()` in contracts, and arguments of `from()` and `tryFrom()` that are not of the backing type. As elsewhere, `if ($status === null)` does not make a nullable value usable as non-null in every construct; `??` does.

### Exceptions

A function that may end by throwing declares each permitted exception class with `#[Throws]`:

```php
final class InsufficientStock extends \DomainException {}

#[Requires('$quantity > 0')]
#[Ensures('$result === $stock - $quantity && $result >= 0')]
#[Throws(InsufficientStock::class, ensures: '$quantity > $stock')]
function take(int $stock, int $quantity): int
{
    if ($quantity > $stock) {
        throw new InsufficientStock('Not enough stock');
    }

    return $stock - $quantity;
}

#[Requires('$quantity > 0')]
#[Ensures('$result === ($quantity <= $stock)')]
function available(int $stock, int $quantity): bool
{
    try {
        take($stock, $quantity);
    } catch (InsufficientStock) {
        return false;
    }

    return true;
}
```

**Contracts.** `#[Ensures]` describes normal returns only. `#[Throws(X::class, ensures: '...')]` permits exceptions of `X` and its subclasses, and its optional condition describes the state in which they leave the function: it may use the parameters, `$this` and `\PHPVerify\old()`, but not `$result`, nor `$this` in a constructor. The attribute is repeatable and declarations may overlap: an exception is permitted when any declaration matches it, and the conditions of **every** matching declaration must hold. An exception that no declaration permits gives **unknown** (`Cannot establish exception coverage.`). At least one `#[Ensures]` is still required; a function that never returns can declare `#[Ensures('false')]`.

**Callers.** After a call, a caller considers the normal return and each declared exception. An outcome whose condition contradicts what is known of the arguments is ruled out. An uncaught exception must be permitted by the caller's own contract.

**Object state.** An exception undoes nothing: every change made before it remains, must lie within the `#[Modifies]` frame, and `$this` must satisfy its class invariants when the exception leaves a method. When a constructor throws, no object is created, while its changes to existing objects remain. A method implementing an interface method may throw only what the interface contract permits, under the interface's conditions.

**Supported classes.** PHP's common exceptions and errors with the standard constructor (`Exception`, `Error`, `TypeError`, `ValueError`, `ArithmeticError`, `JsonException` and the SPL exceptions, among others), and classes of the source with an empty body that extend one of them. They are created with up to three positional arguments: a string message, an `int` code and a previous exception, none of which is modelled; only the class is. A caught exception can be thrown again or passed as the previous one.

**Handlers.** `try` supports several `catch` clauses, several classes in one clause, nesting, rethrowing and `finally`. Clauses are tried in order; where only a parent class is known, as after a call, each clause that may match is explored, and a class ruled out by one clause stays ruled out in later and outer ones. A `finally` block runs on every path, including `return`, `break` and `continue`; a returned value is fixed before it runs, while changes it makes to objects remain, and a return or exception inside it replaces the pending one.

**Runtime errors are not catchable here.** An operation that may fail, such as a division by zero, an overflow or an unmet precondition, stays an unproved obligation and gives **unknown** even inside a `try` that would catch PHP's error, as do unsupported operations and undecided solver queries.

Not supported (always **unknown**): exceptions that declare members or implement interfaces, exception classes not listed above or not declared in the source, `getMessage()` and other reads of an exception, `instanceof`, comparing exceptions or storing them in arrays or properties, and exceptions as parameters or return values.

### Objects

Final classes declared in the analysed source can be created, read, changed and passed around. A class that is not `final`, is abstract, extends another class, uses traits, declares property hooks (on ordinary or constructor-promoted properties) or magic methods other than `__construct`, or is declared more than once gives **unknown** wherever it is used, since code the analysis never sees could change how its objects behave. Interfaces declared in the source can be implemented (see [Interfaces](#interfaces)), but interface types give **unknown**.

```php
#[Invariant('$this->balance >= 0')]
final class Account
{
    #[Requires('$balance >= 0')]
    #[Ensures('$this->balance === $balance')]
    public function __construct(private int $balance) {}

    #[Requires('$amount > 0 && $amount <= 1000000 && $this->balance <= 1000000')]
    #[Modifies('$this->balance')]
    #[Ensures('$this->balance === \PHPVerify\old($this->balance) + $amount && $result === $this->balance')]
    public function deposit(int $amount): int
    {
        $this->balance = $this->balance + $amount;

        return $this->balance;
    }
}
```

Both methods verify. `deposit()` may read `$this->balance` in its precondition only because the constructor, and every method writing the property, is verified with a contract, which makes `Account` trusted (see the trust boundary below); without the constructor contract it gives **unknown**.

**Model.** An object is identified by a reference into a symbolic heap, never copied as a value. Assigning, passing or returning an object copies the reference, so every variable naming the same object sees each change, and two object parameters may name the same object unless a precondition says otherwise. Each property has a value and, separately, an initialization state: reading an uninitialized typed property gives **unknown**. `new` allocates a reference distinct from every existing object, including parameters and objects reachable through their properties. Typed properties, nullable object references (`?Account`), promoted constructor properties, plain property assignments (compound assignments and increments of properties give **unknown**), `readonly`, visibility and `$this` are supported; property types follow the parameter types listed under [Supported subset](#supported-subset), plus final classes of the source.

**Trust boundary.** Objects are assumed to be created through their constructor and changed only through the analysed code: creation or modification by reflection, `Closure::bind`, unserialization or cloning lies outside the model, and code outside the analysed source must respect the preconditions of the constructors and methods it calls. Within that boundary, a function may assume that an object it receives is well formed — its private, protected and readonly properties are initialized and satisfy their declared refinements and invariants — only when its class is *trusted*: every method that may write its properties is verified with a contract, and so is its constructor — or it has none, its properties all have defaults without refinements, and it declares no invariants. A method may write properties when it assigns, increments, unsets or references one, passes one to a call, or contains a closure, `eval`, `include` or `require`, whose code the analysis cannot see; such a method without a verified contract leaves the class untrusted. Results that rely on a class that turns out not to be trusted, or on a contract that is no longer verified, are revoked to **unknown** after all declarations are verified. A public mutable property can be unset or reassigned by unseen code, so reading it from an object the function did not create gives **unknown**; a violation that depends on the state of a supplied object is reported as **unknown**, not disproved, since that state may be unreachable.

**Property visibility.** Reading and writing a property are decided separately. A write needs the property's set visibility: the one declared with PHP 8.4's `private(set)`, `protected(set)` or `public(set)`, otherwise its ordinary visibility, which `readonly` narrows to `protected(set)`. A `readonly` property can therefore be initialized only from within its class, even on a new object, unless it is declared `public(set)`. A write PHP would reject gives **unknown**. A `readonly` or `private(set)` reference protects only the reference: the object it names can still change through its own accessible properties. Asymmetric visibility is parsed only when the parser targets PHP 8.4 or later, as the default one does when it runs there.

**Constructors.** A constructor runs with a fresh `$this`, must initialize every typed property without a default and must establish the class's invariants before it returns. Within it, `readonly` properties may be assigned once. `new C(...)` requires access to the constructor — a private or protected constructor only from within its class, as through a static factory — checks the constructor's preconditions, and afterwards the object satisfies its postconditions and invariants.

**Methods and calls.** Instance methods (`$object->method(...)`) and static methods are bound statically through the declared final class of the receiver, which must be non-null; private and protected methods are callable only from their class. As for functions, the callee is used only through its verified contract. `#[Modifies]` lists the objects (`'$account'`) or properties (`'$this->balance'`) a method or function may change; targets are resolved with the identities the parameters have on entry. **Without `#[Modifies]`, a declaration may change no object that existed when it was called**; objects it creates itself are exempt. Every property write is checked against the frame, even through another variable naming the same object, and a caller keeps everything outside the callee's frame unchanged. In postconditions, `\PHPVerify\old(expression)` evaluates its argument in the state on entry. A call with an empty frame that returns no object or array leaves the heap unchanged.

**Loops.** A loop that writes properties, calls methods with frames or creates objects gives every property of every class the function may use a fresh value at the loop head, constrained only to keep the values and initialization of objects outside the enclosing frame, to keep initialized `readonly` values, and to keep initialized properties initialized. A loop invariant must restate whatever later code needs about changed properties. Single objects are not reset individually.

**Invariants.** `#[Invariant('...')]` on a class states a condition over private, protected or readonly properties of `$this` that hold no objects; it may use operators and built-in functions, but no other variables, calls or `\PHPVerify\old()`. Invariants follow a *visible-state* discipline:

- constructors establish them; every method must re-establish them for `$this` at each return and when an exception leaves it, and a function returning an object for that object;
- before a call or `new`, the objects passed must satisfy their invariants, which then hold for them and for the result after it;
- on entry, a function assumes them of its receiver and object parameters only when their class is trusted;
- objects read from properties are never assumed to satisfy them, and properties an invariant reads can be written only through `$this`.

While a method has broken its own invariant, calling another method on `$this` gives **unknown**.

#### Interfaces

A final class may implement interfaces declared in the source, including through interfaces they extend. Each method implementing an interface method with a contract must honour that contract, with the interface's parameters bound by position:

- it must accept every call the interface preconditions allow — it may require less, never more;
- it may change only what the interface `#[Modifies]` allows;
- at every return reached under the interface preconditions it must establish the interface postconditions — it may ensure more, never less;
- under the interface preconditions it may throw only exceptions the interface permits, with the conditions declared there.

Parameter types must be exactly the interface's, and a parameter with a default in the interface needs one in the implementation, of any value; the return type may be narrower, as `int` for `?int`. An incompatible implementation gives **unknown** (`Cannot establish contract compatibility …` or `Cannot establish contract compatibility.`). Interface methods are not verified on their own and are reported as **unknown**. Since calls through an interface type could reach implementations outside the analysed source, interface types themselves remain unsupported and no closed world is assumed: calls are verified only through the final class. The contract of an interface that no selected file declares at top level is not known, so its implementations are checked against their own contracts only; select the interface's file together with them.

Not supported (always **unknown**): non-final or abstract classes, inheritance, traits, property hooks, magic methods other than `__construct`, interface types, `parent::`, `static::` and dynamic calls, `clone`, `instanceof`, element writes to properties (`$this->items[] = ...`), freshness in contracts (identity such as `$a !== $b` is supported), invariants over nested objects, and objects in loops that need per-object reasoning.

## Limits

Exploration is bounded to 2048 steps across all paths, where each statement execution, each assignment, compound assignment or increment, each call, and each branch of a conditional expression with effects spends one step, as does each exception a call may throw and each empty `catch` body it reaches (a `finally` block is explored once per path entering it; a loop body is explored once per path reaching the loop, so nested loops multiply; finding the variables a loop changes visits each statement once per analysis and scans each expression within the node limit); to 4096 syntax nodes per statement or contract expression; and to 64 KiB per compiled expression (its term plus its safety condition, checked for every sub-expression of program code and contracts). Deeply branching, self-amplifying, very long or long-chained expressions therefore produce **unknown**; so do long sequences of writes to large nested arrays, whose terms grow with each write. What one function accumulates across all paths (path conditions, obligations, object state and instantiated contracts) is bounded to 16 MiB, checked before each term is built; beyond it the result is **unknown** (`Accumulated symbolic size limit exceeded.`). Analyses within the default limits stay below PHP's default `memory_limit` of 128 MB in the measured worst cases. A loop that changes object state adds one quantified condition per property of every class the function may use, so its cost grows with the number of those classes and properties. Queries about arrays involve quantifiers over positions, so the solver may answer unknown for satisfiable ones, notably for string values of `int|string` array parameters. No analysis of loops other than those described under [Loops](#loops), calls other than those described under [Function calls](#function-calls), arrays other than those described under [Arrays](#arrays), objects other than those described under [Objects](#objects), references, database state, side effects, dynamic typing, floats or framework internals. A verified result applies only to the specified properties, typed inputs and supported model; it does not establish requirements correctness or compiler/runtime correctness. This initial implementation requires independent validation before production use.

## Development

### Structure

Class names end with their role (`…Rule`, `…Handler`, `…Data`, `…Enum`, `…Policy`, `…Interface`, `…Exception`), and each role has its own folder:

| Path | Contents |
| --- | --- |
| `src/` | Public entry points: `SourceVerifier`, `FunctionVerifier`, `VerificationResult`, `VerificationStatus`, the `Requires`, `Ensures`, `Throws`, `Modifies` and `Invariant` attributes. |
| `src/Project/` | `DeclarationIndex`, which combines separately parsed files, and the files and results of a project. |
| `src/Runner/` | `VerificationRunner` and `GenerationRunner`, which every entry point uses: configuration, source discovery, generated files (`TestFileStore`), and the reports in `Report/`. |
| `src/Generation/` | Test generation without PHPUnit: `TestPlanner`, inputs (`InputGenerator`, `ObjectBuilder`), object states (`StateEstablisher`, `SequenceExplorer`), their `Value/`s and established outcomes (`Expectation/`). `PhpUnit/` renders the plans. |
| `src/Bridge/` | Optional console commands shared by the Laravel service provider and the Symfony bundle. |
| `src/Analysis/Heap/` | The symbolic heap (`HeapScope`), modification frames (`FrameResolver`), loop heap effects and class trust. |
| `src/Analysis/Compiler/` | `ExpressionCompiler`, `ExpressionRuleInterface` and `EvaluationOrderInterface`; `Rule/` holds one rule per expression kind, `Builtin/` the built-in functions and their registry. |
| `src/Analysis/Call/` | `CallResolverInterface`, through which the analysis obtains callee contracts. |
| `src/Analysis/Loop/` | `LoopContractResolverInterface`, through which the analysis obtains loop invariants and measures. |
| `src/Analysis/Execution/` | `ExecutionEngine`, `ControlFlowExecutor`, `ProofObligationCollector`, and the handler and context interfaces; `Handler/` holds one handler per statement kind, `Completion/` the constructs receiving returns, exceptions, breaks and continues, `Loop/` the iteration checks. |
| `src/Analysis/Semantics/` | Integer semantics: bounded for program code, mathematical for contracts. |
| `src/Analysis/Policy/` | Overridable defaults: integer range, analysis limits, which variables count as locals, which function or static method a call certainly invokes. |
| `src/Analysis/{Data,Enum,Exception,Smt}/` | Immutable values, enums, analysis exceptions, and the SMT-LIB term builder. |
| `src/Contract/` | Reading signatures and contract attributes, with `Data/`, `Enum/` and `Policy/` subfolders. |
| `src/Verification/` | Checking the collected proof obligations with the solver; the declarations of a source, verified results and the contract-based call resolver. |
| `src/Solver/` | The solver interface and the Z3 integration. |

### Extending

Defaults are methods, not constants, and every collaborator is passed into its constructor, so behaviour can be changed without editing the package:

- **New statement:** implement `StatementHandlerInterface` and add it by overriding `ExecutionEngine::defaultHandlers()`, or pass a handler list to the constructor. Evaluate expressions through the `ExecutionContextInterface`: `evaluations()` applies assignments, increments, calls and throws and returns the state and value of every path that completes, each of which the handler must continue; `evaluateWithEffects()` does the same for handlers that continue on one path and gives **unknown** when there are several; `evaluate()` accepts only expressions without updates or calls, other than calls a rule compiles directly such as built-in functions, and gives **unknown** for others, checking every node before compiling, so a handler cannot silently drop an update even inside an operand a rule does not compile. A handler continuing one state on several branches reserves the path and condition of each further branch through `size()` before building it, as `IfHandler` and `SwitchHandler` do. Both apply the expression node limit, and both reject expressions with other effects (`print`, `include`/`require`, `eval`, `exit`, `yield`, shell execution, `clone`) wherever they occur, with `Unsupported side-effecting expression`, so no rule can discard them either.
- **Completions:** a handler ending a path sends a `CompletionData` (return, exception, break or continue) to `ExecutionContextInterface::completions()` and returns no state for it. A handler that intercepts completions of nested statements walks them inside `CompletionStack::within()` with a `CompletionFrameInterface`, which returns a completion to pass it outwards or `null` to hold it. A frame that a `break` or `continue` level counts implements `JumpTargetInterface`, as `LoopFrame` and `SwitchFrame` do.
- **Exceptions:** `ThrowableRegistry` decides which exception classes are supported (`parents()`, `unsupportedDeclaration()`); override `ClassRegistry::throwables()` to supply another. A class added to `parents()` must have PHP's standard exception constructor.
- **New expression:** implement `ExpressionRuleInterface` and add it through `ExpressionCompiler::defaultRules()` or the constructor. Binary integer operators can extend `AbstractIntegerBinaryRule` and override `operators()`. Compound assignments and increments are compiled through the same rules, so a rule for an operator also defines its compound assignment. An update inside a node is supported only if the node's rule implements `EvaluationOrderInterface` and lists the operand containing it among the operands PHP always evaluates, in evaluation order; a rule for a conditional construct implements `ConditionalEvaluationInterface` instead and describes PHP's evaluation as a `DecisionData`: the operands evaluated first, a test over them, and what follows either result. Extending `AbstractConditionalRule` derives the compiled term from the same description. An effect in an operand the description omits gives **unknown**. `MatchRule` and `SwitchDispatchRule` take their comparison from the overridable `comparison()`, and `LooseEqualityRule` the supported types from `equal()`. A rule for a kind of expression the defaults support must come before them. Rules that implement neither interface keep working for update-free expressions.
- **Integer width:** override `IntegerModelPolicy::minimum()` and `maximum()` and pass the policy to the `BoundedIntegerSemantics` of the program `ExpressionCompiler`. The engine's program semantics are the single authority: they bound arithmetic results, integer literals and parameter values, so these cannot disagree. As in PHP, a negative literal is a negated positive one, so `-128` is outside a signed 8-bit model just as `-9223372036854775808` is not an `int` literal in 64-bit PHP.
- **Contract semantics:** pass a different `ExpressionCompiler` as `FunctionVerifier`'s contract compiler. A contract expression's safety condition is checked: if a precondition may be undefined for some typed input, or a postcondition may be undefined on some return path, the result is `unknown` (`Cannot establish contract well-definedness.`). With the default mathematical semantics, arithmetic never overflows, but division can still be undefined: a divisor that may be zero, or an inexact `/`. Assignments and increments in a contract give **unknown**.
- **Limits:** construct `AnalysisLimitsPolicy` with other values, or override `maxSteps()`, `maxExpressionNodes()`, `maxTermLength()`, `maxAccumulatedLength()`, `allowsExpression()` or `allowsExpressions()`, and pass it to the program `ExpressionCompiler` (`limits:`). That compiler is the single authority: the engine takes its step limit from it, and the default contract compiler shares it. A custom contract compiler uses the limits it is constructed with. The arguments of a built-in call must fit in `maxTermLength()` together, which is checked while they are compiled, before the function builds its term.
- **Built-in functions:** implement `BuiltinFunctionInterface` and pass a `BuiltinFunctionRegistry` listing it to the program `ExpressionCompiler` (`builtins:`), or override `BuiltinFunctionRegistry::defaultFunctions()`. The default contract compiler shares the registry, so a built-in is available in program code and contracts alike. `BuiltinFunctionRule` compiles the calls, passing the arguments compiled by `ExpressionCompiler::compileOperands()`. A result that uses an argument more than once should bind it with `SmtBuilder::let()` instead of repeating its term, as `min()` and `max()` do.
- **Call resolution:** `FunctionCallPolicy` decides which function or static method a name-resolved call certainly invokes: `globalFunction()` for built-ins, `declaredFunction()` and `staticMethod()` for declarations of the source. The program `ExpressionCompiler` owns it (`functions:`); the default contract compiler and `FunctionVerifier::scope()` share it. Override it to trust other resolutions.
- **Call semantics:** the engine obtains callee contracts through `CallResolverInterface`, passed to `ExecutionEngine::analyse()`. `FunctionVerifier` supplies a `ContractCallResolver` for the `VerificationScope` it is given; override `FunctionVerifier::callResolver()` to change it. Without a scope, calls of declared functions give **unknown**. Every call form (function, method and static calls, `new` and first-class callables) is an effect of the expression unless a rule other than `CallResultRule`, such as `BuiltinFunctionRule`, compiles it directly. This holds whether or not `CallResultRule` is installed, so a rule that skips an operand never discards a call; without `CallResultRule`, calls that no rule compiles directly give **unknown**.
- **Loops:** loop handlers extend `AbstractLoopHandler`, or override its `execute()` as `ForeachHandler` does, which checks the invariant and measure through `LoopIteration`; implement `iterate()` for the evaluation order, `repeated()` for the parts executed on every iteration and, if any, `initial()` for expressions evaluated once before the head, as `for` initializers are. `ExecutionContextInterface::loops()` returns the `LoopContext` which walks loop bodies and resolves `break` and `continue`. The engine obtains invariants and measures through `LoopContractResolverInterface`, passed to `ExecutionEngine::analyse()`; `FunctionVerifier` supplies a `ContractLoopResolver` reading them with `LoopContractReader`. Override `FunctionVerifier::loopResolver()`, or `LoopContractReader::invariantTag()` and `variantTag()`, to change them. Without a resolver, loops give **unknown**. A loop that terminates by construction passes an intrinsic measure to `LoopIteration::begin()`, used when the loop declares none. Reserved contract functions, `\PHPVerify\position()` (`PositionRule`) and `\PHPVerify\nextKey()` (`NextKeyRule`), extend `AbstractReservedFunctionRule` and are rules of `ContractExpressionCompiler`, the default contract compiler; a custom contract compiler extends it to keep them.
- **Variable effects:** a statement inside a loop must be executed by a handler implementing `VariableEffectsInterface`, whose `modifiedVariables()` lists every variable the statement may assign, remove or retype, including on paths it completes abruptly, which an enclosing `try` may resume, resolving nested statements and expressions through `ExecutionContextInterface::modifiedBy()` (which asks their registered handlers and, for expressions, the side-effect evaluator's update scan). The default handlers implement it; a handler that changes nothing returns an empty list. A statement whose handler does not implement it makes the loop **unknown**, and a declaration that omits a change is caught at every edge back to the head and gives **unknown**, never a wrong verdict. Declarations are computed once per statement and analysis, and expressions are scanned within the expression node limit.
- **Initialization states:** `SymbolicStateData::initialization()` tells whether a variable is definitely initialized (it has a binding), definitely uninitialized or potentially initialized (`InitializationEnum`). A missing binding alone never proves that a variable does not exist: a state built with the constructor treats every unlisted variable as potentially initialized unless its creator passes the state of unlisted variables, as `SymbolicStateData::entry()` does for a function body, where only the parameters exist. `withoutVariables()` makes variables definitely uninitialized, as `unset()` does, and `withPotential()` potentially initialized. At a loop head, a declared modified variable without a value at entry is potentially initialized, and every edge back to the head must keep each other variable's initialization state; a handler that introduces a variable it does not declare, or returns a state that no longer establishes which variables are uninitialized, makes the loop **unknown**.
- **Types and names:** symbolic values carry a `TypeInterface` (`SortEnum` for `int` and `bool`, `ByteStringType`, `NullableType`, `NullType`, `ArrayType`, `IntStringType`, `ArrayKeyType`, `NeverType`), which defines their SMT sort, the domain of typed values (delegating integer ranges to the integer semantics), PHP identity and which values it accepts by conversion, as a `?int` return type accepts `int` and `null`. A type comparing its values with those of types it does not accept, as `ArrayKeyType` compares keys with ints and strings, implements `IdentityComparableInterface`, which `StrictEqualityRule` consults. `IntStringType` (any `int|string` value) and `ArrayKeyType` (a key as PHP stores it) share `AbstractIntStringType`: identity, truthiness and string conversion are those of the `int` or string held, and `arrayKey()` converts a value to the key it addresses as an offset. Types with offsets implement `OffsetReadableInterface` (existence and value) and `OffsetWritableInterface` (write, append and unset); `ArrayType` builds its terms with `PhpArraySmt`. Override `TypeMapper::sorts()` or `named()`, `PhpDocTypeParser::scalars()` or `generic()` for PHPDoc types, `VariablePolicy::nonLocal()` or the `SymbolNamingPolicy` methods.
- **Solver:** implement `Solver`, or extend `Z3Solver` and override `command()`, `script()` or the timeout bounds. A script must contain `SmtBuilder::preamble()`, which declares the datatypes the terms use, before its constants.
- **Declared variable types:** `AssignmentHandler` converts assigned values to the types a `VariableTypesInterface` reads from the statement's doc comment. `ExecutionEngine` reads none by default (`UndeclaredVariableTypes`); `FunctionVerifier`'s default engine uses `PhpDocVariableTypes` for `@var`.
- **Objects:** `ClassRegistry` decides which classes are supported (`unsupportedDeclaration()`, `supportedMagicMethods()`, `assertInvariantSupported()`); override `FunctionVerifier::classes()` to supply another. `FunctionVerifier::frameResolver()` returns the `FrameResolver` that turns `#[Modifies]` targets into heap entries (`entry()`); `classTrust()` the `ClassTrustInterface` deciding which classes' objects may be assumed well formed (default `ScopeClassTrust`); `invariants()` the `InvariantChecker` building invariant conditions; `compatibility()` the `ContractCompatibility` relating implementations to interface contracts. `HeapScope` takes a `LoopHeapEffects`, whose `changes()`, `allocates()` and `mayCallUserCode()` decide whether a loop changes object state, using `PropertyWriteScanner::isWrite()`. A `LoopHeapEffects` that wrongly reports a loop as leaving object state unchanged is caught at the loop's back edges and gives **unknown**. Replacing the frame, trust, invariant or compatibility services moves the trust boundary itself, which the analysis cannot check.
- **Entry points and reports:** call `VerificationRunner::run()` with a `RunRequestData` and a `ReportOutputInterface`, or `verify()` for the `ReportData` alone, which a `ReporterInterface` presents.
- **Enums:** `ClassRegistry::enums()` returns the `EnumRegistry` deciding which enums are supported. `EnumType` is their type, `EnumScope` (`enums:` of `ExpressionCompiler`) gives the rules the enums of the analysed source.
- **Test generation:** `SourceVerifier::explore()` returns the `ExplorationData` of a verified declaration: its paths, preconditions and symbols. `TestPlanner::create()` takes a `GenerationLimitsPolicy` (solver calls, inputs, objects, nesting, compared elements, repetitions, and for object states: calls, states, argument lists, solver calls and seconds) and a `CandidateValuePolicy`, whose `representative()` and `boundary()` choose the values to try; a new kind of value implements `ValueInterface`, or `TermValueInterface` when one term denotes it. A `TestPlanData` does not depend on PHPUnit, so another writer can replace `TestClassRenderer`.
- **Wiring:** pass replacements into `FunctionVerifier` and `SourceVerifier`; omitted arguments use the defaults.
- **Ordering:** handlers and rules are tried in list order and the first whose `supports()` accepts the node is used. Prepend an entry to override a built-in, append it to cover nodes the built-ins leave unclaimed, or pass a complete list to replace the defaults. A node no entry supports gives `unknown`.

Tests need a real Z3 executable. Keep unsupported constructs explicit: an unsupported construct must give `unknown`, never `verified`. Add positive, negative and boundary tests for every semantic extension. `tests/ExtensionPointTest.php` shows each extension point in use.

`tests/Integration` runs the framework commands in real applications and is skipped unless they are installed, which needs network access:

```sh
tests/Integration/install.sh laravel '13.*' /tmp/apps/laravel-13
tests/Integration/install.sh symfony '7.4.*' /tmp/apps/symfony-7.4
PHPVERIFY_APPS=/tmp/apps composer test -- tests/Integration
```

## Docker development

No local PHP, Composer or Z3 installation is required.

```sh
docker compose build
docker compose run --rm phpverify composer install
docker compose run --rm phpverify composer test
docker compose run --rm phpverify php bin/phpverify verify examples/reservation.php
docker compose run --rm phpverify php bin/phpverify verify examples/account.php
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

- the `Requires`, `Ensures`, `Throws`, `Modifies` and `Invariant` attributes and the meaning of contract expressions, including `\PHPVerify\old()`;
- `SourceVerifier`, `FunctionVerifier`, `VerificationResult` and `VerificationStatus`;
- the extension points listed under [Extending](#extending), including their interfaces, constructor arguments and overridable default methods;
- verification semantics: which constructs are supported and which results they give;
- the arguments of the `phpverify`, `phpverify:verify` and `phpverify:generate-tests` commands, `phpverify.json`, the JSON reports, the ownership marker of generated files, the `PHPVERIFY_Z3` variable and exit statuses;
- `PHPVerifyServiceProvider` and `PHPVerifyBundle`.

Verification soundness takes priority over compatibility. If a supported construct was verified unsoundly, the fix is released even when it changes a verified result to unknown or disproved, and the changelog states the impact. Result messages and the human-readable command output are not a stable machine-readable format.

The release procedure is described in [RELEASING.md](RELEASING.md).

## Roadmap

Provisional milestones, not release commitments. Actual versions follow the changes made.

| Version | Scope |
| --- | --- |
| 0.1.0 | Symbolic verification engine |
| 0.2.0 | Extended operators and arithmetic |
| 0.3.0 | Function calls and contract composition |
| 0.4.0 | Loops, invariants and termination |
| 0.5.0 | Arrays, strings and collections |
| 0.6.0 | Objects and instance methods |
| 0.7.0 | Exceptions, `try`/`catch`/`finally` and `void` functions |
| 0.8.0 | Advanced control flow: `switch`, `match`, ternaries, `throw` expressions, effects in conditional operands and loose comparison |
| 0.9.0 | Project-wide verification, shared runner, default parameters, Laravel and Symfony integrations |
| 0.10.0 | Enums and automated test generation (current) |
| 0.11.0 | Application state and UI model verification |
| 1.0.0 | Stable, independently validated public API |

## License

[MIT](LICENSE)
