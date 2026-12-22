# Changelog

All notable changes to PHPVerify are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html). See [Versioning and compatibility](README.md#versioning-and-compatibility) for what counts as a compatible change.

## [Unreleased]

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

[Unreleased]: https://github.com/jbumaniss/phpverify/compare/v0.2.0...HEAD
[0.2.0]: https://github.com/jbumaniss/phpverify/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/jbumaniss/phpverify/releases/tag/v0.1.0
