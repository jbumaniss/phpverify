<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Stmt;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\ExecutionEngine;
use PHPVerify\Analysis\Execution\Handler\ReturnHandler;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;
use PHPVerify\Analysis\Policy\AnalysisLimitsPolicy;
use PHPVerify\Analysis\Policy\IntegerModelPolicy;
use PHPVerify\Analysis\Semantics\BoundedIntegerSemantics;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\FunctionVerifier;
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
        self::assertStringContainsString('Cannot establish integer safety.', $result->message);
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
        self::assertStringContainsString($expected === VerificationStatus::Unknown ? 'Cannot establish integer safety.' : 'hold', $result->message);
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

    public function testAppendedHandlerReachesUnclaimedExpressionStatements(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result === $x')]
            function traced(int $x): int { trace($x); return $x; }
            PHP;

        $default = $this->verifyWith($source);

        self::assertSame(VerificationStatus::Unknown, $default->status);
        self::assertStringContainsString('Unsupported expression statement: Expr_FuncCall', $default->message);
        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source, $this->engineWith(append: [new CallIgnoringHandler()]))->status);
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
            function isZero(int $x): bool { return $x == 0; }
            PHP;

        $default = $this->verifyWith($source);

        self::assertSame(VerificationStatus::Unknown, $default->status);
        self::assertStringContainsString('Unsupported expression: Expr_BinaryOp_Equal', $default->message);
        self::assertSame(VerificationStatus::Verified, $this->verifyWith($source, $this->engineWithRules(append: [new IntegerEqualityRule()]))->status);
    }

    public function testCustomExpressionRuleKeepsOperandOverflowObligations(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result === ($x === -1)')]
            function isMinusOne(int $x): bool { return $x + 1 == 0; }
            PHP;

        $result = $this->verifyWith($source, $this->engineWithRules(append: [new IntegerEqualityRule()]));

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('Cannot establish integer safety.', $result->message);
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

    public function testSideEffectFreeEvaluationRejectsUpdates(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Ensures('$result === $x')]
            function traced(int $x): int { echo $x++; return $x; }
            PHP;

        $result = $this->verifyWith($source, $this->engineWith(append: [new EchoEvaluatingHandler()]));

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('Unsupported update in an expression evaluated without side effects.', $result->message);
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
 * Test rule for loose equality between integers, which PHP evaluates like strict equality.
 */
final class IntegerEqualityRule implements ExpressionRuleInterface
{
    public function supports(Expr $node): bool
    {
        return $node instanceof BinaryOp\Equal;
    }

    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        $left = $compiler->compile($node->left, $variables)->requireSort(SortEnum::Int);
        $right = $compiler->compile($node->right, $variables)->requireSort(SortEnum::Int);

        return new ExpressionData(SortEnum::Bool, SmtBuilder::apply('=', $left->term, $right->term), SmtBuilder::and($left->safe, $right->safe));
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
