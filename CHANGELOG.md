# Changelog

All notable changes to PHPVerify are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html). See [Versioning and compatibility](README.md#versioning-and-compatibility) for what counts as a compatible change.

## [Unreleased]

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

[Unreleased]: https://github.com/jbumaniss/phpverify/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/jbumaniss/phpverify/releases/tag/v0.1.0
