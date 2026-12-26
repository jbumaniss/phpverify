<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Scalar;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Compiler\Rule\ArithmeticRule;
use PHPVerify\Analysis\Compiler\Rule\CallResultRule;
use PHPVerify\Analysis\Compiler\Rule\IntegerLiteralRule;
use PHPVerify\Analysis\Compiler\Rule\VariableReadRule;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\ExecutionEngine;
use PHPVerify\Analysis\Execution\Handler\ReturnHandler;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;
use PHPVerify\Analysis\Execution\VariableEffectsInterface;
use PHPVerify\Analysis\Policy\AnalysisLimitsPolicy;
use PHPVerify\Analysis\Policy\FunctionCallPolicy;
use PHPVerify\Analysis\Compiler\Builtin\BuiltinFunctionInterface;
use PHPVerify\Analysis\Compiler\Builtin\BuiltinFunctionRegistry;
use PHPVerify\Analysis\Compiler\Rule\AbstractConditionalRule;
use PHPVerify\Analysis\Compiler\Rule\SwitchDispatchRule;
use PHPVerify\Analysis\Data\DecisionData;
use PHPVerify\Analysis\Data\OutcomeData;
use PHPVerify\Analysis\Policy\IntegerModelPolicy;
use PHPVerify\Analysis\Policy\VariablePolicy;
use PHPVerify\Analysis\Semantics\BoundedIntegerSemantics;
use PHPVerify\Analysis\Semantics\MathematicalIntegerSemantics;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\FunctionVerifier;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Proves that the documented extension points change behaviour without editing package code.
 */
final class ExtensionPointTest extends TestCase
{
    private const string INCREMENT = <<<'PHP'
        <?php
        #[\PHPVerify\Requires('$x <= 1000')]
        #[\PHPVerify\Ensures('$result === $x + 1')]
        function increment(int $x): int { return $x + 1; }
        PHP;

    public function testDefaultIntegerModelVerifiesIncrement(): void
    {
        self::assertSame(VerificationStatus::Verified, $this->verifyWith(self::INCREMENT)->status);
    }

    public function testCustomIntegerModelChangesOverflowBounds(): void
    {
        $engine = new ExecutionEngine(new ExpressionCompiler(new BoundedIntegerSemantics($this->eightBitModel())));

        $result = $this->verifyWith(self::INCREMENT, $engine);

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('Cannot establish operation safety.', $result->message);
    }

    public function testIntegerModelAlsoBoundsParameterDomains(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result <= 127')]
            function identity(int $x): int { return $x; }
            PHP;
        $engine = new ExecutionEngine(new ExpressionCompiler(new BoundedIntegerSemantics($this->eightBitModel())));

        self::assertSame(VerificationStatus::Disproved, $this->verifyWith($source)->status);
        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source, $engine)->status);
    }

    public function testBoundedContractSemanticsRejectOverflowingPostcondition(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result + 1 > $result')]
            function identity(int $x): int { return $x; }
            PHP;

        $bounded = $this->verifyWith($source, contractCompiler: new ExpressionCompiler(new BoundedIntegerSemantics()));

        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source)->status);
        self::assertSame(VerificationStatus::Unknown, $bounded->status);
        self::assertStringContainsString('Cannot establish contract well-definedness.', $bounded->message);
        self::assertSame('((v_x 9223372036854775807))', $bounded->counterexample);
    }

    public function testBoundedContractSemanticsRejectOverflowingPrecondition(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Requires('$x + 1 > 0')]
            #[\PHPVerify\Ensures('$result === $x')]
            function identity(int $x): int { return $x; }
            PHP;

        $bounded = $this->verifyWith($source, contractCompiler: new ExpressionCompiler(new BoundedIntegerSemantics()));

        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source)->status);
        self::assertSame(VerificationStatus::Unknown, $bounded->status);
        self::assertStringContainsString('Cannot establish contract well-definedness.', $bounded->message);
    }

    public function testContractDefinednessHoldsUnderPrecondition(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Requires('$x < 100')]
            #[\PHPVerify\Ensures('$result + 1 > $result')]
            function identity(int $x): int { return $x; }
            PHP;

        $bounded = $this->verifyWith($source, contractCompiler: new ExpressionCompiler(new BoundedIntegerSemantics()));

        self::assertSame(VerificationStatus::Verified, $bounded->status);
    }

    #[DataProvider('eightBitLiterals')]
    public function testIntegerModelBoundsLiterals(string $body, VerificationStatus $expected): void
    {
        $engine = new ExecutionEngine(new ExpressionCompiler(new BoundedIntegerSemantics($this->eightBitModel())));
        $source = "<?php\n#[\\PHPVerify\\Ensures('\$result === \$result')]\nfunction literal(): int { {$body} }";

        $result = $this->verifyWith($source, $engine);

        self::assertSame($expected, $result->status, $result->message);
        self::assertStringContainsString($expected === VerificationStatus::Unknown ? 'Cannot establish operation safety.' : 'hold', $result->message);
    }

    /**
     * @return iterable<string, array{string, VerificationStatus}>
     */
    public static function eightBitLiterals(): iterable
    {
        yield 'largest literal' => ['return 127;', VerificationStatus::Verified];
        yield 'literal above maximum' => ['return 128;', VerificationStatus::Unknown];
        yield 'negated largest literal' => ['return -127;', VerificationStatus::Verified];
        yield 'negated literal above maximum' => ['return -128;', VerificationStatus::Unknown];
        yield 'assigned literal above maximum' => ['$x = 200; return 1;', VerificationStatus::Unknown];
        yield 'condition literal above maximum' => ['if (300 > 0) { return 1; } return 1;', VerificationStatus::Unknown];
        yield 'unreachable literal above maximum' => ['if (false) { return 200; } return 1;', VerificationStatus::Verified];
    }

    public function testBoundedContractSemanticsBoundLiterals(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result < 128')]
            function identity(int $x): int { return $x; }
            PHP;
        $semantics = new BoundedIntegerSemantics($this->eightBitModel());

        $result = $this->verifyWith($source, new ExecutionEngine(new ExpressionCompiler($semantics)), new ExpressionCompiler($semantics));

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('Cannot establish contract well-definedness.', $result->message);
    }

    #[DataProvider('oversizedExpressions')]
    public function testSizeLimitCoversEveryExpression(string $source): void
    {
        $limited = $this->verifyWith($source, $this->engineWithLimits(new AnalysisLimitsPolicy(termLength: 200)));

        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source)->status);
        self::assertSame(VerificationStatus::Unknown, $limited->status);
        self::assertStringContainsString('Symbolic expression size limit exceeded.', $limited->message);
    }

    #[DataProvider('updateBudgets')]
    public function testEachUpdateSpendsAnExplorationStep(int $steps, VerificationStatus $expected): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result === 0')]
            function chained(int $x): int { $a = $b = $c = 0; return $a; }
            PHP;

        $result = $this->verifyWith($source, $this->engineWithLimits(new AnalysisLimitsPolicy(steps: $steps)));

        self::assertSame($expected, $result->status);
        if ($expected === VerificationStatus::Unknown) {
            self::assertStringContainsString('Control-flow exploration limit exceeded.', $result->message);
        }
    }

    /**
     * Two statements and three updates spend five steps.
     *
     * @return iterable<string, array{int, VerificationStatus}>
     */
    public static function updateBudgets(): iterable
    {
        yield 'exactly enough steps' => [5, VerificationStatus::Verified];
        yield 'one step short' => [4, VerificationStatus::Unknown];
    }

    #[DataProvider('nodeBudgets')]
    public function testStatementExpressionsAreBoundedByNodeLimit(string $body, int $nodes, VerificationStatus $expected): void
    {
        $source = "<?php #[\\PHPVerify\\Ensures('\$result === 0')] function bounded(int \$x): int { {$body} }";

        $result = $this->verifyWith($source, $this->engineWithLimits(new AnalysisLimitsPolicy(expressionNodes: $nodes)));

        self::assertSame($expected, $result->status);
        if ($expected === VerificationStatus::Unknown) {
            self::assertStringContainsString('Symbolic expression node limit exceeded.', $result->message);
        }
    }

    /**
     * `$a = $b = 0` has five nodes; `$x - $x` has three.
     *
     * @return iterable<string, array{string, int, VerificationStatus}>
     */
    public static function nodeBudgets(): iterable
    {
        yield 'chained assignment at the limit' => ['$a = $b = 0; return $a;', 5, VerificationStatus::Verified];
        yield 'chained assignment over the limit' => ['$a = $b = 0; return $a;', 4, VerificationStatus::Unknown];
        yield 'update-free return at the limit' => ['return $x - $x;', 3, VerificationStatus::Verified];
        yield 'update-free return over the limit' => ['return $x - $x;', 2, VerificationStatus::Unknown];
    }

    public function testLongAssignmentChainCannotBypassStepLimit(): void
    {
        $chain = implode(' = ', array_map(static fn (int $i): string => "\$v{$i}", range(1, 20)));
        $source = "<?php #[\\PHPVerify\\Ensures('\$result === 0')] function chained(int \$x): int { {$chain} = 0; return \$v1; }";

        $limited = $this->verifyWith($source, $this->engineWithLimits(new AnalysisLimitsPolicy(steps: 10)));

        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source)->status);
        self::assertSame(VerificationStatus::Unknown, $limited->status);
        self::assertStringContainsString('Control-flow exploration limit exceeded.', $limited->message);
    }

    #[DataProvider('oversizedUpdateExpressions')]
    public function testDefaultLimitsBoundOversizedUpdateExpressions(string $expression, string $message): void
    {
        $source = "<?php #[\\PHPVerify\\Ensures('true')] function large(int \$x): int { \$y = {$expression}; return 0; }";

        $result = $this->verifyWith($source);

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString($message, $result->message);
    }

    /**
     * Assigning a chain of n variables to `$y` has 2n + 3 nodes and spends n + 3 steps.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function oversizedUpdateExpressions(): iterable
    {
        $variables = static fn (int $count): array => array_map(static fn (int $i): string => "\$v{$i}", range(1, $count));

        yield 'chain over the step limit' => [implode(' = ', $variables(2046)) . ' = 0', 'Control-flow exploration limit exceeded.'];
        yield 'chain over the node limit' => [implode(' = ', $variables(2047)) . ' = 0', 'Symbolic expression node limit exceeded.'];
        yield 'sum of assignments over the node limit' => [implode(' + ', array_map(static fn (string $v): string => "({$v} = 1)", $variables(1100))), 'Symbolic expression node limit exceeded.'];
    }

    #[DataProvider('intdivUses')]
    public function testFunctionCallPolicyGovernsProgramAndContracts(string $source): void
    {
        $untrusting = new class extends FunctionCallPolicy {
            public function globalFunction(FuncCall $call): ?string
            {
                return null;
            }
        };
        $engine = new ExecutionEngine(new ExpressionCompiler(functions: $untrusting));

        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source)->status);
        self::assertSame(VerificationStatus::Unknown, $this->verifyWith($source, $engine)->status);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function intdivUses(): iterable
    {
        yield 'program call' => ["<?php #[\\PHPVerify\\Requires('\$x >= 0')] #[\\PHPVerify\\Ensures('\$result * 2 <= \$x')] function halve(int \$x): int { return intdiv(\$x, 2); }"];
        yield 'contract call' => ["<?php #[\\PHPVerify\\Ensures('\\\\intdiv(\$x, 1) === \$result')] function same(int \$x): int { return \$x; }"];
    }

    #[DataProvider('intdivUses')]
    public function testBuiltinRegistryGovernsProgramAndContracts(string $source): void
    {
        $engine = new ExecutionEngine(new ExpressionCompiler(builtins: new BuiltinFunctionRegistry([])));

        self::assertSame(VerificationStatus::Unknown, $this->verifyWith($source, $engine)->status);
    }

    public function testRegisteredBuiltinIsUsableInProgramAndContracts(): void
    {
        $source = "<?php #[\\PHPVerify\\Requires('\$x >= 0 && \$x < 1000')] #[\\PHPVerify\\Ensures('\$result === \\\\twice(\$x)')] function same(int \$x): int { return twice(\$x); }";
        $twice = new class implements BuiltinFunctionInterface {
            public function name(): string
            {
                return 'twice';
            }

            public function accepts(int $arguments): bool
            {
                return $arguments === 1;
            }

            public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
            {
                return $compiler->integers()->arithmetic(SmtBuilder::apply('*', '2', $arguments[0]->term), $arguments[0]->safe);
            }
        };
        $engine = new ExecutionEngine(new ExpressionCompiler(builtins: new BuiltinFunctionRegistry([$twice])));

        self::assertSame(VerificationStatus::Unknown, $this->verifyWith($source)->status);
        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source, $engine)->status);
    }

    public function testFunctionCallPolicyGovernsCallsOfDeclaredFunctions(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result === $x')]
            function identity(int $x): int { return $x; }
            #[\PHPVerify\Ensures('$result === $y')]
            function caller(int $y): int { return identity($y); }
            PHP;
        $untrusting = new class extends FunctionCallPolicy {
            public function declaredFunction(FuncCall $call): ?string
            {
                return null;
            }
        };
        $verify = static function (?ExecutionEngine $engine) use ($source): VerificationStatus {
            $parser = (new ParserFactory())->createForHostVersion();
            $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');

            return (new SourceVerifier($solver, $parser, new FunctionVerifier($parser, $solver, engine: $engine)))->verify($source)[1]->status;
        };

        self::assertSame(VerificationStatus::Verified, $verify(null));
        self::assertSame(VerificationStatus::Unknown, $verify(new ExecutionEngine(new ExpressionCompiler(functions: $untrusting))));
    }

    public function testOverriddenLimitMethodsBoundUpdates(): void
    {
        $limits = new class extends AnalysisLimitsPolicy {
            public function maxSteps(): int
            {
                return 4;
            }

            public function maxExpressionNodes(): int
            {
                return 5;
            }
        };
        $source = static fn (string $body): string => "<?php #[\\PHPVerify\\Ensures('\$result === 0')] function limited(int \$x): int { {$body} }";
        $engine = $this->engineWithLimits($limits);

        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source('$a = $b = 0; return $a;'), $engine)->status);
        self::assertStringContainsString('Control-flow exploration limit exceeded.', $this->verifyWith($source('$a = 0; $b = $a; return $b;'), $engine)->message);
        self::assertStringContainsString('Symbolic expression node limit exceeded.', $this->verifyWith($source('$a = $b = 0 - 0; return $a;'), $engine)->message);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function oversizedExpressions(): iterable
    {
        $large = '$b' . str_repeat(' && $b', 30);
        $function = static fn (string $contracts, string $body): string => "<?php\n{$contracts}\nfunction large(bool \$b): bool { {$body} }";
        $ensures = "#[\\PHPVerify\\Ensures('\$result === \$b')]";

        yield 'assigned value' => [$function($ensures, "\$c = {$large}; return \$b;")];
        yield 'returned value' => [$function($ensures, "return {$large};")];
        yield 'branch condition' => [$function($ensures, "if ({$large}) { return \$b; } return \$b;")];
        yield 'precondition' => [$function("#[\\PHPVerify\\Requires('{$large} || \$b === \$b')]\n{$ensures}", 'return $b;')];
        yield 'postcondition' => [$function("#[\\PHPVerify\\Ensures('{$large} || \$result === \$b')]", 'return $b;')];
    }

    public function testCustomLimitsAreEnforced(): void
    {
        $engine = $this->engineWithLimits(new AnalysisLimitsPolicy(steps: 1));
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result === $x')]
            function copy(int $x): int { $y = $x; return $y; }
            PHP;

        $result = $this->verifyWith($source, $engine);

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('Control-flow exploration limit exceeded.', $result->message);
    }

    public function testCustomStatementHandlerExtendsSupportedSubset(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result === $x')]
            function trace(int $x): int { echo 'tracing'; return $x; }
            PHP;
        $engine = new class extends ExecutionEngine {
            protected function defaultHandlers(): array
            {
                return [...parent::defaultHandlers(), new EchoIgnoringHandler()];
            }
        };

        self::assertSame(VerificationStatus::Unknown, $this->verifyWith($source)->status);
        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source, $engine)->status);
    }

    public function testAppendedHandlerReachesUnclaimedStatements(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result === $x')]
            function traced(int $x): int { echo $x; return $x; }
            PHP;

        $default = $this->verifyWith($source);

        self::assertSame(VerificationStatus::Unknown, $default->status);
        self::assertStringContainsString('Unsupported statement: Stmt_Echo', $default->message);
        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source, $this->engineWith(append: [new EchoIgnoringHandler()]))->status);
    }

    public function testPrependedHandlerOverridesCallStatements(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result === $x')]
            function traced(int $x): int { trace($x); return $x; }
            PHP;

        $default = $this->verifyWith($source);

        self::assertSame(VerificationStatus::Unknown, $default->status);
        self::assertStringContainsString('Unsupported call to trace()', $default->message);
        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source, $this->engineWith(prepend: [new CallIgnoringHandler()]))->status);
    }

    public function testFirstSupportingHandlerWins(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result >= 0')]
            function absolute(int $x): int { if ($x < 0) { return 0; } return $x; }
            PHP;
        $rejecting = new RejectingHandler(Stmt\If_::class);

        $prepended = $this->verifyWith($source, $this->engineWith(prepend: [$rejecting]));

        self::assertSame(VerificationStatus::Unknown, $prepended->status);
        self::assertStringContainsString('Rejected statement.', $prepended->message);
        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source, $this->engineWith(append: [$rejecting]))->status);
    }

    public function testHandlerListReplacesDefaults(): void
    {
        $engine = new ExecutionEngine(handlers: [new ReturnHandler()]);
        $assigning = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result === $x')]
            function copy(int $x): int { $y = $x; return $y; }
            PHP;
        $returning = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result === $x')]
            function identity(int $x): int { return $x; }
            PHP;

        $replaced = $this->verifyWith($assigning, $engine);

        self::assertSame(VerificationStatus::Unknown, $replaced->status);
        self::assertStringContainsString('Unsupported expression statement: Expr_Assign', $replaced->message);
        self::assertSame(VerificationStatus::Verified, $this->verifyWith($returning, $engine)->status);
    }

    public function testCustomExpressionRuleExtendsSupportedSubset(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result === ($x === 0)')]
            function isZero(int $x): bool { return ($x === 0 xor false); }
            PHP;

        $default = $this->verifyWith($source);

        self::assertSame(VerificationStatus::Unknown, $default->status);
        self::assertStringContainsString('Unsupported expression: Expr_BinaryOp_LogicalXor', $default->message);
        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source, $this->engineWithRules(append: [new BooleanXorRule()]))->status);
    }

    public function testCustomExpressionRuleKeepsOperandOverflowObligations(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result === ($x === -1)')]
            function isMinusOne(int $x): bool { return ($x + 1 === 0 xor false); }
            PHP;

        $result = $this->verifyWith($source, $this->engineWithRules(append: [new BooleanXorRule()]));

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('Cannot establish operation safety.', $result->message);
        self::assertNotNull($result->counterexample);
    }

    public function testFirstSupportingRuleWins(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Requires('$x >= 0 && $x <= 10')]
            #[\PHPVerify\Ensures('$result === $x + $x')]
            function double(int $x): int { return $x * 2; }
            PHP;
        $rejecting = new RejectingRule(BinaryOp\Mul::class);

        $prepended = $this->verifyWith($source, $this->engineWithRules(prepend: [$rejecting]));

        self::assertSame(VerificationStatus::Unknown, $prepended->status);
        self::assertStringContainsString('Rejected expression.', $prepended->message);
        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source, $this->engineWithRules(append: [$rejecting]))->status);
    }

    public function testUpdatesUseTheCompilerArithmeticRules(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Requires('$x >= 0 && $x <= 10')]
            #[\PHPVerify\Ensures('$result === 2 * $x + 1')]
            function update(int $x): int { $x *= 2; $x++; return $x; }
            PHP;

        $rejectingIncrement = $this->verifyWith($source, $this->engineWithRules(prepend: [new RejectingRule(BinaryOp\Plus::class)]));
        $rejectingCompound = $this->verifyWith($source, $this->engineWithRules(prepend: [new RejectingRule(BinaryOp\Mul::class)]));

        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source)->status);
        self::assertSame(VerificationStatus::Unknown, $rejectingIncrement->status);
        self::assertStringContainsString('Rejected expression.', $rejectingIncrement->message);
        self::assertSame(VerificationStatus::Unknown, $rejectingCompound->status);
        self::assertStringContainsString('Rejected expression.', $rejectingCompound->message);
    }

    #[DataProvider('eightBitOperations')]
    public function testIntegerModelBoundsUpdatesAndDivision(string $body, string $precondition, VerificationStatus $expected): void
    {
        $source = "<?php #[\\PHPVerify\\Requires('{$precondition}')] #[\\PHPVerify\\Ensures('true')] function bounded(int \$x): int { {$body} }";
        $engine = new ExecutionEngine(new ExpressionCompiler(new BoundedIntegerSemantics($this->eightBitModel())));

        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source)->status);
        self::assertSame($expected, $this->verifyWith($source, $engine)->status);
    }

    public static function eightBitOperations(): iterable
    {
        yield 'increment below the maximum' => ['$x++; return $x;', '$x === 126', VerificationStatus::Verified];
        yield 'increment at the maximum' => ['$x++; return $x;', '$x === 127', VerificationStatus::Unknown];
        yield 'decrement at the minimum' => ['$x--; return $x;', '$x === -128', VerificationStatus::Unknown];
        yield 'compound addition past the maximum' => ['$x += 2; return $x;', '$x === 126', VerificationStatus::Unknown];
        yield 'division of the minimum by minus one' => ['return $x / -1;', '$x === -128', VerificationStatus::Unknown];
        yield 'intdiv of the minimum by minus one' => ['return \intdiv($x, -1);', '$x === -128', VerificationStatus::Unknown];
        yield 'modulo of the minimum by minus one' => ['return $x % -1;', '$x === -128', VerificationStatus::Verified];
    }

    #[DataProvider('updatesInsideUndeclaredRule')]
    public function testUpdatesInsideRulesWithoutDeclaredEvaluationOrderAreUnknown(string $body): void
    {
        $source = "<?php #[\\PHPVerify\\Requires('\$x < 1000')] #[\\PHPVerify\\Ensures('\$result === \$x + 1')] "
            . "function selected(int \$x, bool \$flag): int { {$body} }";

        $result = $this->verifyWith($source, $this->engineWithRules(prepend: [new BooleanMatchRule()]));

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('Unsupported update or call in Expr_Match', $result->message);
    }

    public static function updatesInsideUndeclaredRule(): iterable
    {
        yield 'update in an unselected arm' => ['$y = match ($flag) { true => $x++, default => 0 }; return $x;'];
        yield 'update in the subject' => ['$y = match ($x++ > 0) { true => 1, default => 0 }; return $x;'];
        yield 'update in a returned match' => ['return match ($flag) { true => ++$x, default => 0 };'];
    }

    public function testRuleDeclaringEvaluationOrderSupportsUpdatesInDeclaredOperands(): void
    {
        $function = static fn (string $body): string => "<?php #[\\PHPVerify\\Requires('\$x < 1000')] #[\\PHPVerify\\Ensures('\$result === \$x + 1')] "
            . "function selected(int \$x, bool \$flag): int { {$body} }";
        $engine = $this->engineWithRules(prepend: [new SubjectFirstMatchRule()]);

        $subject = $this->verifyWith($function('$y = match ($x++ > 0) { true => 1, default => 0 }; return $x;'), $engine);
        $arm = $this->verifyWith($function('$y = match ($flag) { true => $x++, default => 0 }; return $x;'), $engine);

        self::assertSame(VerificationStatus::Verified, $subject->status);
        self::assertSame(VerificationStatus::Unknown, $arm->status);
        self::assertStringContainsString('Unsupported update or call in Expr_Match', $arm->message);
    }

    public function testCompleteRuleListWithoutUpdateRuleKeepsUpdateStatements(): void
    {
        $rules = [new IntegerLiteralRule(), new VariableReadRule(new VariablePolicy()), new ArithmeticRule()];
        $engine = new ExecutionEngine(new ExpressionCompiler(rules: $rules));
        $function = static fn (string $body): string => "<?php #[\\PHPVerify\\Requires('\$x < 1000')] #[\\PHPVerify\\Ensures('\$result === \$x + 1')] function next(int \$x): int { {$body} }";

        self::assertSame(VerificationStatus::Verified, $this->verifyWith($function('$y = $x; $y++; return $y;'), $engine)->status);
        self::assertStringContainsString('Unsupported expression: Expr_PreInc', $this->verifyWith($function('return ++$x + 0;'), $engine)->message);
    }

    public function testConditionalRuleWithoutUpdatesStillCompiles(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Requires('$x < 1000')]
            #[\PHPVerify\Ensures('($flag && $result === $x + 1) || (!$flag && $result === $x)')]
            function selected(int $x, bool $flag): int { return match ($flag) { true => $x + 1, default => $x }; }
            PHP;

        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source, $this->engineWithRules(prepend: [new BooleanMatchRule()]))->status);
    }

    public function testRuleOmittingAnOperandWithEffectsIsUnknown(): void
    {
        $source = static fn (string $right): string => "<?php #[\\PHPVerify\\Requires('\$x < 1000')] #[\\PHPVerify\\Ensures('\$result === \$x')] function kept(int \$x): int { \$y = \$x > 0 && {$right}; return \$x; }";
        $engine = $this->engineWithRules(prepend: [new ForgetfulAndRule()]);

        $forgotten = $this->verifyWith($source('$x++ > 0'), $engine);

        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source('$x > 1'), $engine)->status);
        self::assertSame(VerificationStatus::Unknown, $forgotten->status);
        self::assertStringContainsString('Unsupported update or call in Expr_BinaryOp_BooleanAnd', $forgotten->message);
    }

    public function testTestOfADecisionKeepsItsSafetyObligation(): void
    {
        $source = static fn (string $precondition): string => "<?php #[\\PHPVerify\\Requires('{$precondition}')] #[\\PHPVerify\\Ensures('\$result === 1')] function tested(int \$x): int { \$y = 0; intdiv(1, \$x) > 0 && (\$y = 1); return 1; }";
        $engine = $this->engineWithRules(prepend: [new DirectAndRule()]);

        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source('$x !== 0'), $engine)->status);
        self::assertSame(VerificationStatus::Unknown, $this->verifyWith($source('true'), $engine)->status);
    }

    public function testSwitchComparisonCanBeReplaced(): void
    {
        $source = "<?php #[\\PHPVerify\\Ensures('\$result === 1')] function same(string \$x): int { switch (\$x) { case \$x: return 1; } return 2; }";

        self::assertStringContainsString('Unsupported loose comparison', $this->verifyWith($source)->message);
        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source, $this->engineWithRules(prepend: [new IdenticalSwitchRule()]))->status);
    }

    #[DataProvider('singlePathExpressions')]
    public function testHandlerContinuingOnOnePathNeverLosesAnother(string $printed, VerificationStatus $expected): void
    {
        $source = "<?php #[\\PHPVerify\\Requires('\$x < 1000')] #[\\PHPVerify\\Ensures('\$result >= 0')] function printed(int \$x): int { \$y = 0; print {$printed}; return \$y; }";

        $result = $this->verifyWith($source, $this->engineWith(prepend: [new PrintEvaluatingHandler()]));

        self::assertSame($expected, $result->status, $result->message);
        if ($expected === VerificationStatus::Unknown) {
            self::assertStringContainsString('its evaluation continues on several paths', $result->message);
        }
    }

    public static function singlePathExpressions(): iterable
    {
        yield 'effects without branches' => ['$y = 1', VerificationStatus::Verified];
        yield 'branches without effects' => ['$x > 0 ? 1 : 2', VerificationStatus::Verified];
        yield 'effects on one branch' => ['$x > 0 ? ($y = -1) : 2', VerificationStatus::Unknown];
    }

    #[DataProvider('conditionallyThrownExceptions')]
    public function testThrownExpressionKeepsItsSafetyObligation(string $precondition, string $body, VerificationStatus $expected): void
    {
        $source = "<?php #[\\PHPVerify\\Requires('{$precondition}')] #[\\PHPVerify\\Ensures('\$result === 1')] function failing(int \$x): int { \$e = new \\LogicException(); {$body} }";

        foreach ([new ExecutionEngine(), $this->engineWithRules(prepend: [new BooleanMatchRule()])] as $engine) {
            $result = $this->verifyWith($source, $engine);

            self::assertSame($expected, $result->status, $result->message);
            if ($expected === VerificationStatus::Unknown) {
                self::assertStringContainsString('Cannot establish operation safety.', $result->message);
            }
        }
    }

    public static function conditionallyThrownExceptions(): iterable
    {
        $body = 'try { throw match (intdiv(1, $x) > 0) { true => $e, default => $e }; } catch (\LogicException) { return 1; }';
        yield 'divisor may be zero' => ['true', $body, VerificationStatus::Unknown];
        yield 'divisor is not zero' => ['$x !== 0', $body, VerificationStatus::Verified];
    }

    #[DataProvider('operandsOfBothBranches')]
    public function testOperandEvaluatedInBothBranchesKeepsItsSafetyObligation(string $precondition, VerificationStatus $expected): void
    {
        $source = "<?php #[\\PHPVerify\\Requires('{$precondition}')] #[\\PHPVerify\\Ensures('true')] function subject(int \$x): bool { return \$x > 5 && intdiv(1, \$x) > 0; }";

        self::assertSame($expected, $this->verifyWith($source, $this->engineWithRules(prepend: [new EagerAndRule()]))->status);
    }

    public static function operandsOfBothBranches(): iterable
    {
        yield 'divisor may be zero' => ['true', VerificationStatus::Unknown];
        yield 'divisor is not zero' => ['$x !== 0', VerificationStatus::Verified];
    }

    public function testDecisionListsStepsSharedByBranchesOnce(): void
    {
        $operands = array_map(static fn (int $value): Expr => new Scalar\Int_($value), range(1, 200));
        $outcome = new OutcomeData(new Scalar\Int_(0));
        $decision = array_reduce(array_reverse($operands), static fn (DecisionData|OutcomeData $next, Expr $operand): DecisionData => new DecisionData([$operand], $operand, $next, $next), $outcome);

        self::assertInstanceOf(DecisionData::class, $decision);
        self::assertSame($operands, $decision->operands());
        self::assertSame([$outcome->expression], $decision->outcomes());
        self::assertSame([...array_slice($operands, 1), $outcome->expression], $decision->conditional());
    }

    public function testSideEffectFreeEvaluationRejectsUpdates(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result === $x')]
            function traced(int $x): int { echo $x++; return $x; }
            PHP;

        $result = $this->verifyWith($source, $this->engineWith(append: [new EchoEvaluatingHandler()]));

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('Unsupported update in an expression evaluated without side effects: Expr_PostInc', $result->message);
    }

    public function testSideEffectFreeEvaluationRejectsUpdatesSkippedByRules(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Requires('$x < 1000')]
            #[\PHPVerify\Ensures('$result === $x')]
            function traced(int $x): int { echo 0 * $x++; return $x; }
            PHP;

        $result = $this->verifyWith($source, $this->echoEngine(new ZeroProductCompiler()));

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('Unsupported update in an expression evaluated without side effects: Expr_PostInc', $result->message);
    }

    #[DataProvider('sideEffectFreeNodeBudgets')]
    public function testSideEffectFreeEvaluationIsBoundedByNodeLimit(int $nodes, VerificationStatus $expected): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('true')]
            function traced(int $x): int { echo $x - $x; return $x; }
            PHP;

        $result = $this->verifyWith($source, $this->echoEngine(new ExpressionCompiler(limits: new AnalysisLimitsPolicy(expressionNodes: $nodes))));

        self::assertSame($expected, $result->status);
        if ($expected === VerificationStatus::Unknown) {
            self::assertStringContainsString('Symbolic expression node limit exceeded.', $result->message);
        }
    }

    /**
     * `$x - $x` has three nodes.
     *
     * @return iterable<string, array{int, VerificationStatus}>
     */
    public static function sideEffectFreeNodeBudgets(): iterable
    {
        yield 'at the limit' => [3, VerificationStatus::Verified];
        yield 'over the limit' => [2, VerificationStatus::Unknown];
    }

    public function testContractsRejectUpdatesSkippedByRules(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('0 * $x++ === 0')]
            function same(int $x): int { return $x; }
            PHP;

        $result = $this->verifyWith($source, contractCompiler: new ZeroProductCompiler(new MathematicalIntegerSemantics()));

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('Unsupported update in an expression evaluated without side effects: Expr_PostInc', $result->message);
    }

    /**
     * @param class-string<ExpressionCompiler> $compiler
     */
    #[DataProvider('skippedCalls')]
    public function testProgramRejectsCallsSkippedByRules(string $call, string $compiler, string $type): void
    {
        $source = "<?php\nclass Box {}\n#[\\PHPVerify\\Ensures('\$result === 0')]\nfunction zero(int \$x): int { return 0 * {$call}; }";

        $result = $this->verifyWith($source, new ExecutionEngine(new $compiler()));

        self::assertSame(VerificationStatus::Unknown, $result->status, $type);
        self::assertStringContainsString('Unsupported update or call in Expr_BinaryOp_Mul', $result->message);
    }

    /**
     * @param class-string<ExpressionCompiler> $compiler
     */
    #[DataProvider('skippedCalls')]
    public function testContractsRejectCallsSkippedByRules(string $call, string $compiler, string $type): void
    {
        $source = "<?php\n#[\\PHPVerify\\Ensures('0 * {$call} === 0')]\nfunction same(int \$x): int { return \$x; }";

        $result = $this->verifyWith($source, contractCompiler: new $compiler(new MathematicalIntegerSemantics()));

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString("Unsupported call in an expression evaluated without side effects: {$type}", $result->message);
    }

    #[DataProvider('skippedEffects')]
    public function testProgramRejectsEffectsSkippedByRules(string $effect, string $type): void
    {
        $source = "<?php\n#[\\PHPVerify\\Ensures('\$result === 0')]\nfunction zero(int \$x): int { return 0 * ({$effect}); }";

        $result = $this->verifyWith($source, new ExecutionEngine(new ZeroProductCompiler()));

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString($type === 'Expr_Throw' ? 'Unsupported update or call in Expr_BinaryOp_Mul' : "Unsupported side-effecting expression: {$type}", $result->message);
    }

    #[DataProvider('skippedEffects')]
    public function testSideEffectFreeEvaluationRejectsEffectsSkippedByRules(string $effect, string $type): void
    {
        $source = "<?php\n#[\\PHPVerify\\Ensures('\$result === \$x')]\nfunction traced(int \$x): int { echo 0 * ({$effect}); return \$x; }";

        $result = $this->verifyWith($source, $this->echoEngine(new ZeroProductCompiler()));

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString("Unsupported side-effecting expression: {$type}", $result->message);
    }

    #[DataProvider('skippedEffects')]
    public function testContractsRejectEffectsSkippedByRules(string $effect, string $type): void
    {
        $source = "<?php\n#[\\PHPVerify\\Ensures('0 * ({$effect}) === 0')]\nfunction same(int \$x): int { return \$x; }";

        $result = $this->verifyWith($source, contractCompiler: new ZeroProductCompiler(new MathematicalIntegerSemantics()));

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString("Unsupported side-effecting expression: {$type}", $result->message);
    }

    #[DataProvider('skippedEffects')]
    public function testLoopConditionsRejectEffectsSkippedByRules(string $effect, string $type): void
    {
        $source = "<?php\n#[\\PHPVerify\\Ensures('\$result === 0')]\nfunction zero(int \$x): int { \$i = 0;\n/** @invariant \$i === 0 @variant 1 - \$i */\nwhile (0 * ({$effect}) > \$i) { \$i++; }\nreturn \$i; }";

        $result = $this->verifyWith($source, new ExecutionEngine(new ZeroProductCompiler()));

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString($type === 'Expr_Throw' ? 'Unsupported update or call in Expr_BinaryOp_Mul' : "Unsupported side-effecting expression: {$type}", $result->message);
    }

    /**
     * Expressions with effects other than updates and calls, which a rule skipping its operand must not discard.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function skippedEffects(): iterable
    {
        yield 'print' => ['print $x', 'Expr_Print'];
        yield 'include' => ['include $x', 'Expr_Include'];
        yield 'eval' => ['eval($x)', 'Expr_Eval'];
        yield 'exit' => ['exit($x)', 'Expr_Exit'];
        yield 'throw' => ['throw new \Exception()', 'Expr_Throw'];
        yield 'yield' => ['yield $x', 'Expr_Yield'];
        yield 'yield from' => ['yield from $x', 'Expr_YieldFrom'];
        yield 'shell execution' => ['`ls`', 'Expr_ShellExec'];
        yield 'clone' => ['clone $x', 'Expr_Clone'];
    }

    public function testSideEffectFreeEvaluationRejectsCallsWithoutCallResultRule(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result === $x')]
            function traced(int $x): int { echo 0 * missing(); return $x; }
            PHP;

        $result = $this->verifyWith($source, $this->echoEngine(new ZeroProductWithoutCallResultCompiler()));

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('Unsupported call in an expression evaluated without side effects: Expr_FuncCall', $result->message);
    }

    /**
     * Every call form, with and without CallResultRule installed.
     *
     * @return iterable<string, array{string, class-string<ExpressionCompiler>, string}>
     */
    public static function skippedCalls(): iterable
    {
        $calls = [
            'unknown function' => ['missing()', 'Expr_FuncCall'],
            'qualified function' => ['\missing()', 'Expr_FuncCall'],
            'static method' => ['Box::make()', 'Expr_StaticCall'],
            'object creation' => ['new Box()', 'Expr_New'],
            'dynamic function' => ['$x()', 'Expr_FuncCall'],
            'first-class callable' => ['strlen(...)', 'Expr_FuncCall'],
        ];
        foreach ($calls as $name => [$call, $type]) {
            yield "{$name} with CallResultRule" => [$call, ZeroProductCompiler::class, $type];
            yield "{$name} without CallResultRule" => [$call, ZeroProductWithoutCallResultCompiler::class, $type];
        }
    }

    public function testPureCallRulesNeedNoCallResultRule(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Requires('$x > -10 && $x < 10')]
            #[\PHPVerify\Ensures('$result === seven() + \abs($x)')]
            function lucky(int $x): int { return seven() + \abs($x); }
            PHP;
        $engine = new ExecutionEngine(new SevenWithoutCallResultCompiler());

        $result = $this->verifyWith($source, $engine, new SevenWithoutCallResultCompiler(new MathematicalIntegerSemantics()));

        self::assertSame(VerificationStatus::Verified, $result->status);
    }

    #[DataProvider('minMaxFunctions')]
    public function testMinMaxTermGrowsLinearlyWithArguments(string $function): void
    {
        $argument = new ExpressionData(SortEnum::Int, SmtBuilder::apply('+', ...array_fill(0, 200, 'v_a')));
        $arguments = implode(', ', array_fill(0, 64, '$a'));
        $compiler = new ExpressionCompiler(limits: new AnalysisLimitsPolicy(termLength: PHP_INT_MAX));

        $result = $compiler->compileSideEffectFree($this->parseExpression("\\{$function}({$arguments})"), ['a' => $argument]);

        self::assertLessThanOrEqual(64 * (strlen($argument->term) + 64), strlen($result->term));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function minMaxFunctions(): iterable
    {
        yield 'min' => ['min'];
        yield 'max' => ['max'];
    }

    public function testDefaultLimitsBoundBuiltinCallsWithManyLargeArguments(): void
    {
        $body = '$a = $x;' . str_repeat(' $a = $a + $a;', 9);
        $arguments = implode(', ', array_fill(0, 200, '$a'));
        $source = "<?php #[\\PHPVerify\\Requires('\$x >= 0 && \$x < 2')] #[\\PHPVerify\\Ensures('true')] function large(int \$x): int { {$body} return \\max({$arguments}); }";

        [$status, $message] = $this->verifyInSubprocess($source, '64M');

        self::assertSame(VerificationStatus::Unknown->value, $status);
        self::assertSame('Symbolic expression size limit exceeded.', $message);
    }

    #[DataProvider('minMaxFunctions')]
    public function testMinMaxBindsNoSymbolOfItsArguments(string $function): void
    {
        $variables = ['a' => new ExpressionData(SortEnum::Int, 's!0'), 'b' => new ExpressionData(SortEnum::Int, 'a!0')];
        $comparison = $function === 'min' ? '<=' : '>=';
        $expected = SmtBuilder::apply('ite', SmtBuilder::apply($comparison, 'a!0', 's!0'), 'a!0', 's!0');

        $result = (new ExpressionCompiler())->compileSideEffectFree($this->parseExpression("\\{$function}(\$b, \$b, \$a)"), $variables);
        $check = (new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3'))->check(['s!0' => 'Int', 'a!0' => 'Int'], SmtBuilder::not(SmtBuilder::apply('=', $result->term, $expected)));

        self::assertSame(SolverStatus::Unsatisfiable, $check->status);
    }

    #[DataProvider('builtinArgumentBudgets')]
    public function testBuiltinArgumentsTogetherRespectTermLength(AnalysisLimitsPolicy $limits, bool $allowed): void
    {
        $compiler = new ExpressionCompiler(limits: $limits, builtins: new BuiltinFunctionRegistry([new FirstArgumentFunction()]));
        $variables = ['a' => new ExpressionData(SortEnum::Int, 'v_a')];

        if (!$allowed) {
            $this->expectException(UnsupportedException::class);
            $this->expectExceptionMessage('Symbolic expression size limit exceeded.');
        }

        $result = $compiler->compileSideEffectFree($this->parseExpression('\first($a, $a, $a)'), $variables);

        self::assertSame('v_a', $result->term);
    }

    /**
     * Each argument `v_a` with safety `true` has seven bytes, so the three arguments have 21.
     *
     * @return iterable<string, array{AnalysisLimitsPolicy, bool}>
     */
    public static function builtinArgumentBudgets(): iterable
    {
        yield 'at the limit' => [new AnalysisLimitsPolicy(termLength: 21), true];
        yield 'over the limit' => [new AnalysisLimitsPolicy(termLength: 20), false];
        yield 'over an overridden limit' => [new class extends AnalysisLimitsPolicy {
            public function maxTermLength(): int
            {
                return 20;
            }
        }, false];
    }

    public function testBuiltinIsNotCompiledWhenItsArgumentsExceedTermLength(): void
    {
        $compiler = new ExpressionCompiler(limits: new AnalysisLimitsPolicy(termLength: 20), builtins: new BuiltinFunctionRegistry([new UnreachableFunction()]));

        $this->expectException(UnsupportedException::class);
        $this->expectExceptionMessage('Symbolic expression size limit exceeded.');

        $compiler->compileSideEffectFree($this->parseExpression('\unreachable($a, $a, $a)'), ['a' => new ExpressionData(SortEnum::Int, 'v_a')]);
    }

    #[DataProvider('contractNodeBudgets')]
    public function testContractsAreBoundedByNodeLimit(string $contracts, int $nodes, VerificationStatus $expected): void
    {
        $source = "<?php\n{$contracts}\nfunction same(int \$x): int { return \$x; }";

        $result = $this->verifyWith($source, $this->engineWithLimits(new AnalysisLimitsPolicy(expressionNodes: $nodes)));

        self::assertSame($expected, $result->status);
        if ($expected === VerificationStatus::Unknown) {
            self::assertStringContainsString('Symbolic expression node limit exceeded.', $result->message);
        }
    }

    /**
     * `$result === $x + 0` and `$x >= $x - 1` have five nodes.
     *
     * @return iterable<string, array{string, int, VerificationStatus}>
     */
    public static function contractNodeBudgets(): iterable
    {
        $ensures = "#[\\PHPVerify\\Ensures('\$result === \$x + 0')]";
        $requires = "#[\\PHPVerify\\Requires('\$x >= \$x - 1')] #[\\PHPVerify\\Ensures('\$result === \$x')]";

        yield 'postcondition at the limit' => [$ensures, 5, VerificationStatus::Verified];
        yield 'postcondition over the limit' => [$ensures, 4, VerificationStatus::Unknown];
        yield 'precondition at the limit' => [$requires, 5, VerificationStatus::Verified];
        yield 'precondition over the limit' => [$requires, 4, VerificationStatus::Unknown];
    }

    public function testCustomHandlerCanEvaluateUpdates(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Requires('$x < 1000')]
            #[\PHPVerify\Ensures('$result === $x + 1')]
            function traced(int $x): int { print $x++; return $x; }
            PHP;

        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source, $this->engineWith(append: [new PrintEvaluatingHandler()]))->status);
    }

    public function testLoopRejectsVariableRemovedByUndeclaredHandler(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Requires('$n === 1')]
            #[\PHPVerify\Ensures('$result === 1')]
            function example(int $n): int
            {
                $x = 1;
                $i = 0;
                /**
                 * @invariant 0 <= $i && $i <= $n
                 * @variant $n - $i
                 */
                while ($i < $n) {
                    unset($x);
                    $i++;
                }

                return $x;
            }
            PHP;

        $result = $this->verifyWith($source, $this->engineWith(prepend: [new UnsetHandler()]));

        self::assertSame(VerificationStatus::Unknown, $result->status, $result->message);
        self::assertStringContainsString('Unsupported loop: the handler of Stmt_Unset does not declare which variables it changes.', $result->message);
    }

    /**
     * @param list<StatementHandlerInterface> $handlers
     */
    #[DataProvider('customLoopHandlers')]
    public function testLoopsWithCustomHandlers(array $handlers, string $body, string $ensures, VerificationStatus $expected, ?string $message = null): void
    {
        $source = "<?php\n#[\\PHPVerify\\Requires('\$n >= 1 && \$n <= 100')]\n#[\\PHPVerify\\Ensures('{$ensures}')]\nfunction example(int \$n): int { \$x = 1; \$i = 0; {$body} }";

        $result = $this->verifyWith($source, $this->engineWith(prepend: $handlers));

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * Custom handlers for `unset($v)` and `echo` inside loops, with and without declared variable effects.
     *
     * @return iterable<string, array{list<StatementHandlerInterface>, string, string, VerificationStatus, 4?: string}>
     */
    public static function customLoopHandlers(): iterable
    {
        $loop = static fn (string $statements, string $invariant = 'true'): string => "/** @invariant 0 <= \$i && \$i <= \$n && ({$invariant}) @variant \$n - \$i */ while (\$i < \$n) { {$statements} \$i++; }";
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;

        yield 'declared removal of an existing variable' => [[new DeclaredUnsetHandler()], $loop('unset($x);') . ' return $i;', '$result === $n', $unknown, 'Unsupported loop: $x changes from Int to no value in an iteration.'];
        yield 'undeclared change of an existing variable' => [[new ZeroingHandler()], $loop('unset($x);') . ' return $x;', '$result === 1', $unknown, 'Unsupported loop: the handler of Stmt_Unset does not declare which variables it changes.'];
        yield 'wrongly declared change of an existing variable' => [[new MisdeclaredZeroingHandler()], $loop('unset($x);') . ' return $x;', '$result === 1', $unknown, 'Unsupported loop: $x changes without being declared modified in an iteration.'];
        yield 'declared change of an existing variable' => [[new DeclaredZeroingHandler()], $loop('unset($x);', '$x === 0 || $x === 1') . ' return $x;', '$result === 0', $unknown, 'Postconditions do not follow from the loop invariants.'];
        yield 'declared change established by the invariant' => [[new DeclaredZeroingHandler()], $loop('unset($x);', '$x === 0 || ($x === 1 && $i === 0)') . ' return $x;', '$result === 0', $verified];
        yield 'declared change of a different variable keeps the others' => [[new DeclaredZeroingHandler()], '$y = 0; ' . $loop('unset($y);') . ' return $x;', '$result === 1', $verified];
        yield 'declared change of the wrong type' => [[new DeclaredFlaggingHandler()], $loop('unset($x);') . ' return $i;', '$result === $n', $unknown, 'Unsupported loop: $x changes from Int to Bool in an iteration.'];
        yield 'declared introduction used within the iteration' => [[new DeclaredZeroingHandler()], $loop('unset($t); $x = $t + 1;', '$x === 1') . ' return $x;', '$result === 1', $verified];
        yield 'declared introduction has no value after the loop' => [[new DeclaredZeroingHandler()], $loop('unset($t);') . ' return $t;', '$result === 0', $unknown, 'Cannot establish variable initialization.'];
        yield 'declared introduction kept at a break' => [[new DeclaredZeroingHandler()], $loop('unset($t); break;') . ' return 0;', '$result === 0', $verified];
        yield 'handler declaring no effects' => [[new DeclaredEchoIgnoringHandler()], $loop('echo $i;') . ' return $i;', '$result === $n', $verified];
        yield 'handler without a declaration' => [[new EchoIgnoringHandler()], $loop('echo $i;') . ' return $i;', '$result === $n', $unknown, 'Unsupported loop: the handler of Stmt_Echo does not declare which variables it changes.'];
        yield 'handler without a declaration outside loops' => [[new EchoIgnoringHandler()], 'echo $i; return $i;', '$result === 0', $verified];
        yield 'nested declared change' => [[new DeclaredZeroingHandler()], $loop('$j = 0; /** @invariant 0 <= $j && $j <= $n @variant $n - $j */ while ($j < $n) { if ($j === 1) { unset($x); } $j++; }') . ' return $x;', '$result === 1', $unknown, 'Postconditions do not follow from the loop invariants.'];
        yield 'nested undeclared change' => [[new MisdeclaredZeroingHandler()], $loop('$j = 0; /** @invariant 0 <= $j && $j <= $n @variant $n - $j */ while ($j < $n) { if ($j === 1) { unset($x); } $j++; }') . ' return $x;', '$result === 1', $unknown, 'Unsupported loop: $x changes without being declared modified in an iteration.'];
        yield 'nested handler without a declaration' => [[new EchoIgnoringHandler()], $loop('$j = 0; /** @invariant 0 <= $j && $j <= $n @variant $n - $j */ while ($j < $n) { if ($j === 1) { echo $j; } $j++; }') . ' return $i;', '$result === $n', $unknown, 'Unsupported loop: the handler of Stmt_Echo does not declare which variables it changes.'];
        yield 'nested declared change seen by the outer loop' => [[new DeclaredZeroingHandler()], $loop('$j = 0; /** @invariant 0 <= $j && $j <= $n && ($x === 0 || ($x === 1 && $j === 0 && $i === 0)) @variant $n - $j */ while ($j < $n) { unset($x); $j++; }', '$x === 0 || ($x === 1 && $i === 0)') . ' return $x;', '$result === 0', $verified];
    }

    public function testLoopModificationsAreDiscoveredOncePerStatement(): void
    {
        $counter = new CountingEchoHandler();
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Requires('$n >= 0 && $n <= 100')]
            #[\PHPVerify\Ensures('$result === $n')]
            function example(int $n): int
            {
                $i = 0;
                /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
                while ($i < $n) {
                    if ($n > 50) { $i++; } else { $i++; }
                    $j = 0;
                    /** @invariant 0 <= $j && $j <= $n @variant $n - $j */
                    while ($j < $n) { echo $j; $j++; }
                }

                return $i;
            }
            PHP;

        $result = $this->verifyWith($source, $this->engineWith(prepend: [$counter]));

        self::assertSame(VerificationStatus::Verified, $result->status, $result->message);
        self::assertSame(1, $counter->declarations);
    }

    /**
     * Builds an engine whose compiler enforces the given limits.
     *
     * @param AnalysisLimitsPolicy $limits Exploration and expression-size limits.
     * @return ExecutionEngine Engine with default handlers.
     */
    private function engineWithLimits(AnalysisLimitsPolicy $limits): ExecutionEngine
    {
        return new ExecutionEngine(new ExpressionCompiler(limits: $limits));
    }

    /**
     * Builds an integer model with the range of a signed 8-bit integer.
     *
     * @return IntegerModelPolicy Model bounded to -128..127.
     */
    private function eightBitModel(): IntegerModelPolicy
    {
        return new class extends IntegerModelPolicy {
            public function minimum(): string
            {
                return '(- 128)';
            }

            public function maximum(): string
            {
                return '127';
            }
        };
    }

    /**
     * Builds an engine whose default handlers are surrounded by extra handlers.
     *
     * @param list<StatementHandlerInterface> $prepend Handlers tried before the defaults.
     * @param list<StatementHandlerInterface> $append Handlers tried after the defaults.
     * @return ExecutionEngine Configured engine.
     */
    private function engineWith(array $prepend = [], array $append = []): ExecutionEngine
    {
        $defaults = (new class extends ExecutionEngine {
            public function defaults(): array
            {
                return $this->defaultHandlers();
            }
        })->defaults();

        return new ExecutionEngine(handlers: [...$prepend, ...$defaults, ...$append]);
    }

    /**
     * Builds an engine with the default handlers and an echo handler that evaluates without side effects.
     *
     * @param ExpressionCompiler $compiler Program compiler.
     * @return ExecutionEngine Engine trying EchoEvaluatingHandler first.
     */
    private function echoEngine(ExpressionCompiler $compiler): ExecutionEngine
    {
        return new class ($compiler) extends ExecutionEngine {
            protected function defaultHandlers(): array
            {
                return [new EchoEvaluatingHandler(), ...parent::defaultHandlers()];
            }
        };
    }

    /**
     * Builds an engine whose program compiler surrounds the default rules with extra rules.
     *
     * @param list<ExpressionRuleInterface> $prepend Rules tried before the defaults.
     * @param list<ExpressionRuleInterface> $append Rules tried after the defaults.
     * @return ExecutionEngine Configured engine.
     */
    private function engineWithRules(array $prepend = [], array $append = []): ExecutionEngine
    {
        $defaults = (new class extends ExpressionCompiler {
            public function defaults(): array
            {
                return $this->defaultRules();
            }
        })->defaults();

        return new ExecutionEngine(new ExpressionCompiler(rules: [...$prepend, ...$defaults, ...$append]));
    }

    /**
     * Verifies the single annotated function in the source with optional replacement collaborators.
     *
     * @param string $source PHP source code with one annotated function.
     * @param ExecutionEngine|null $engine Replacement symbolic executor.
     * @param ExpressionCompiler|null $contractCompiler Replacement contract compiler.
     * @return VerificationResult Result for the function.
     */
    /**
     * Verifies a single-function source in a PHP process with a memory limit, so exhausting it fails the test.
     *
     * @return array{string, string} Status value and message, or the process output when it did not finish.
     */
    private function verifyInSubprocess(string $source, string $memoryLimit): array
    {
        $script = sprintf(
            'require %s; $r = (new PHPVerify\SourceVerifier(new PHPVerify\Solver\Z3Solver(getenv("PHPVERIFY_Z3") ?: "z3")))->verify(stream_get_contents(STDIN))[0]; echo $r->status->value, "\n", $r->message;',
            var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
        );
        $process = proc_open([PHP_BINARY, '-d', "memory_limit={$memoryLimit}", '-r', $script], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], $source);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($process);
        $lines = explode("\n", trim((string) $output), 2);

        return [$lines[0], $lines[1] ?? ''];
    }

    private function parseExpression(string $expression): Expr
    {
        $statement = (new ParserFactory())->createForHostVersion()->parse("<?php {$expression};")[0] ?? null;
        self::assertInstanceOf(Stmt\Expression::class, $statement);

        return $statement->expr;
    }

    private function verifyWith(string $source, ?ExecutionEngine $engine = null, ?ExpressionCompiler $contractCompiler = null): VerificationResult
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $functions = new FunctionVerifier($parser, $solver, engine: $engine, contractCompiler: $contractCompiler);
        $results = (new SourceVerifier($solver, $parser, $functions))->verify($source);

        self::assertCount(1, $results);

        return $results[0];
    }
}

/**
 * Test handler that treats echo statements as having no effect on the analysed values.
 */
/**
 * Test handler removing local variables, as `unset($x)` does, without declaring it.
 */
class UnsetHandler implements StatementHandlerInterface
{
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Unset_;
    }

    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        return [$state->withoutVariables(self::names($statement))];
    }

    /**
     * @return list<string>
     */
    public static function names(Stmt $statement): array
    {
        $vars = $statement instanceof Stmt\Unset_ ? $statement->vars : [];

        return array_map(static fn (Expr $var): string => $var instanceof Expr\Variable && is_string($var->name) ? $var->name : throw new UnsupportedException('Unsupported unset target.'), $vars);
    }
}

/**
 * Test handler removing local variables and declaring them modified.
 */
final class DeclaredUnsetHandler extends UnsetHandler implements VariableEffectsInterface
{
    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        return self::names($statement);
    }
}

/**
 * Test handler treating `unset($v)` as `$v = 0`, without declaring it.
 */
class ZeroingHandler implements StatementHandlerInterface
{
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Unset_;
    }

    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        foreach (UnsetHandler::names($statement) as $name) {
            $state = $state->withVariable($name, $this->value());
        }

        return [$state];
    }

    protected function value(): ExpressionData
    {
        return new ExpressionData(SortEnum::Int, SmtBuilder::integer(0));
    }
}

/**
 * Test handler treating `unset($v)` as `$v = 0` and declaring it.
 */
final class DeclaredZeroingHandler extends ZeroingHandler implements VariableEffectsInterface
{
    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        return UnsetHandler::names($statement);
    }
}

/**
 * Test handler treating `unset($v)` as `$v = 0` while declaring that it changes nothing.
 */
final class MisdeclaredZeroingHandler extends ZeroingHandler implements VariableEffectsInterface
{
    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        return [];
    }
}

/**
 * Test handler treating `unset($v)` as `$v = true` and declaring it.
 */
final class DeclaredFlaggingHandler extends ZeroingHandler implements VariableEffectsInterface
{
    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        return UnsetHandler::names($statement);
    }

    protected function value(): ExpressionData
    {
        return new ExpressionData(SortEnum::Bool, SmtBuilder::true());
    }
}

/**
 * Test handler treating echo statements as having no effect and declaring that they change nothing.
 */
final class DeclaredEchoIgnoringHandler implements StatementHandlerInterface, VariableEffectsInterface
{
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Echo_;
    }

    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        return [$state];
    }

    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        return [];
    }
}

/**
 * Test handler counting how often its variable effects are requested.
 */
final class CountingEchoHandler implements StatementHandlerInterface, VariableEffectsInterface
{
    public int $declarations = 0;

    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Echo_;
    }

    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        return [$state];
    }

    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        ++$this->declarations;

        return [];
    }
}

final class EchoIgnoringHandler implements StatementHandlerInterface
{
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Echo_;
    }

    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        return [$state];
    }
}

/**
 * Test handler that treats function-call statements as having no effect on the analysed values.
 */
final class CallIgnoringHandler implements StatementHandlerInterface
{
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Expression && $statement->expr instanceof Expr\FuncCall;
    }

    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        return [$state];
    }
}

/**
 * Test handler that refuses one statement class, so the result must stay unknown.
 */
final readonly class RejectingHandler implements StatementHandlerInterface
{
    /**
     * @param class-string<Stmt> $statementClass Statement class to refuse.
     */
    public function __construct(private string $statementClass) {}

    public function supports(Stmt $statement): bool
    {
        return $statement instanceof $this->statementClass;
    }

    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        throw new UnsupportedException('Rejected statement.');
    }
}

/**
 * Test rule for xor between Booleans.
 */
final class BooleanXorRule implements ExpressionRuleInterface
{
    public function supports(Expr $node): bool
    {
        return $node instanceof BinaryOp\LogicalXor;
    }

    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        $left = $compiler->compile($node->left, $variables)->requireSort(SortEnum::Bool);
        $right = $compiler->compile($node->right, $variables)->requireSort(SortEnum::Bool);

        return new ExpressionData(SortEnum::Bool, SmtBuilder::apply('xor', $left->term, $right->term), SmtBuilder::and($left->safe, $right->safe));
    }
}

/**
 * Test rule that refuses one expression class, so the result must stay unknown.
 */
final readonly class RejectingRule implements ExpressionRuleInterface
{
    /**
     * @param class-string<Expr> $expressionClass Expression class to refuse.
     */
    public function __construct(private string $expressionClass) {}

    public function supports(Expr $node): bool
    {
        return $node instanceof $this->expressionClass;
    }

    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        throw new UnsupportedException('Rejected expression.');
    }
}

/**
 * Test handler that evaluates the echoed expression without side effects and keeps the state.
 */
final class EchoEvaluatingHandler implements StatementHandlerInterface
{
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Echo_;
    }

    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        return $context->evaluate($statement->exprs[0], $state) === null ? [] : [$state];
    }
}

/**
 * Test handler that evaluates a printed expression with its side effects.
 */
final class PrintEvaluatingHandler implements StatementHandlerInterface
{
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Expression && $statement->expr instanceof Expr\Print_;
    }

    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        $evaluation = $statement instanceof Stmt\Expression && $statement->expr instanceof Expr\Print_
            ? $context->evaluateWithEffects($statement->expr->expr, $state)
            : null;

        return $evaluation === null ? [] : [$evaluation->state->withPath($context->obligations()->assumeSafe($evaluation->state->path, $evaluation->value))];
    }
}

/**
 * Test rule compiling a two-arm match on a Boolean subject, whose arms PHP evaluates conditionally.
 */
class BooleanMatchRule implements ExpressionRuleInterface
{
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\Match_ && count($node->arms) === 2;
    }

    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        $subject = $compiler->compile($node->cond, $variables)->requireSort(SortEnum::Bool);
        $selected = $compiler->compile($node->arms[0]->body, $variables);
        $other = $compiler->compile($node->arms[1]->body, $variables)->requireSort($selected->sort);

        return new ExpressionData(
            $selected->sort,
            SmtBuilder::apply('ite', $subject->term, $selected->term, $other->term),
            SmtBuilder::and($subject->safe, SmtBuilder::apply('ite', $subject->term, $selected->safe, $other->safe)),
        );
    }
}

/**
 * Test rule whose decision for `&&` leaves out the right operand.
 */
final class ForgetfulAndRule extends AbstractConditionalRule
{
    public function supports(Expr $node): bool
    {
        return $node instanceof BinaryOp\BooleanAnd;
    }

    public function decision(Expr $node): DecisionData
    {
        $outcome = new OutcomeData($node->left);

        return new DecisionData([$node->left], $node->left, $outcome, $outcome);
    }
}

/**
 * Test rule whose decision for `&&` tests the left operand without listing it as evaluated first.
 */
final class DirectAndRule extends AbstractConditionalRule
{
    public function supports(Expr $node): bool
    {
        return $node instanceof BinaryOp\BooleanAnd;
    }

    public function decision(Expr $node): DecisionData
    {
        return new DecisionData([], $node->left, new OutcomeData($node->right), new OutcomeData(new Expr\ConstFetch(new Name('false'))));
    }
}

/**
 * Test rule for `&&` evaluating the right operand whichever way the left one decides.
 */
final class EagerAndRule extends AbstractConditionalRule
{
    public function supports(Expr $node): bool
    {
        return $node instanceof BinaryOp\BooleanAnd;
    }

    public function decision(Expr $node): DecisionData
    {
        $false = new OutcomeData(new Expr\ConstFetch(new Name('false')));

        return new DecisionData(
            [$node->left],
            $node->left,
            new DecisionData([$node->right], $node->right, new OutcomeData($node->right), $false),
            new DecisionData([$node->right], $node->right, $false, $false),
        );
    }
}

/**
 * Test rule entering switch cases by identity.
 */
final class IdenticalSwitchRule extends SwitchDispatchRule
{
    protected function comparison(Expr $subject, Expr $condition): Expr
    {
        return new BinaryOp\Identical($subject, $condition);
    }
}

/**
 * Test rule that also declares the match subject, the only operand PHP always evaluates.
 */
final class SubjectFirstMatchRule extends BooleanMatchRule implements EvaluationOrderInterface
{
    public function evaluationOrder(Expr $node): array
    {
        return [$node->cond];
    }
}

/**
 * Test rule that folds `0 * $operand` to zero without compiling the operand.
 */
final class ZeroProductRule implements ExpressionRuleInterface
{
    public function supports(Expr $node): bool
    {
        return $node instanceof BinaryOp\Mul && $node->left instanceof Scalar\Int_ && $node->left->value === 0;
    }

    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        return $compiler->integers()->arithmetic('0', SmtBuilder::true());
    }
}

/**
 * Test compiler trying ZeroProductRule before the default rules, without CallResultRule.
 */
final class ZeroProductWithoutCallResultCompiler extends ExpressionCompiler
{
    protected function defaultRules(): array
    {
        return [new ZeroProductRule(), ...array_values(array_filter(parent::defaultRules(), static fn (ExpressionRuleInterface $rule): bool => !$rule instanceof CallResultRule))];
    }
}

/**
 * Test rule compiling the pure call `seven()` to 7.
 */
final class SevenRule implements ExpressionRuleInterface
{
    public function supports(Expr $node): bool
    {
        return $node instanceof FuncCall && $node->name instanceof Node\Name && $node->name->toLowerString() === 'seven' && $node->getArgs() === [];
    }

    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        return $compiler->integers()->arithmetic('7', SmtBuilder::true());
    }
}

/**
 * Test compiler trying SevenRule before the default rules, without CallResultRule.
 */
final class SevenWithoutCallResultCompiler extends ExpressionCompiler
{
    protected function defaultRules(): array
    {
        return [new SevenRule(), ...array_values(array_filter(parent::defaultRules(), static fn (ExpressionRuleInterface $rule): bool => !$rule instanceof CallResultRule))];
    }
}

/**
 * Test built-in returning its first argument.
 */
final class FirstArgumentFunction implements BuiltinFunctionInterface
{
    public function name(): string
    {
        return 'first';
    }

    public function accepts(int $arguments): bool
    {
        return $arguments > 0;
    }

    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        return $arguments[0];
    }
}

/**
 * Test built-in that must not be compiled.
 */
final class UnreachableFunction implements BuiltinFunctionInterface
{
    public function name(): string
    {
        return 'unreachable';
    }

    public function accepts(int $arguments): bool
    {
        return true;
    }

    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        throw new \LogicException('Built-in compiled despite oversized arguments.');
    }
}

/**
 * Test compiler trying ZeroProductRule before the default rules.
 */
final class ZeroProductCompiler extends ExpressionCompiler
{
    protected function defaultRules(): array
    {
        return [new ZeroProductRule(), ...parent::defaultRules()];
    }
}
