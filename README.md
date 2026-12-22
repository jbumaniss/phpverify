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

Unsupported syntax, reachable overflow or fallthrough, inconsistent preconditions and undecidable solver queries produce **unknown**, never verified. A counterexample is expressed using solver variables prefixed with `v_`. Exit status: 0 all selected contracts verified; 1 at least one disproved; 2 unknown, error or no annotated declarations.

## Limits

No analysis of callers, assignments, loops, arbitrary function calls, instance methods, database state, side effects, dynamic typing, floats or framework internals. A verified result applies only to the specified properties, typed inputs and supported model; it does not establish requirements correctness or compiler/runtime correctness. This initial implementation requires independent validation before production use.

## Development

`src/Analysis` models expressions and control flow; `FunctionVerifier` constructs verification obligations; `src/Solver` isolates solver integration. Tests require a real Z3 executable. Keep unsupported constructs explicit and add positive, negative and boundary tests for every semantic extension.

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
