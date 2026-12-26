<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionEngine;
use PHPVerify\Analysis\Execution\ProofObligationCollector;
use PHPVerify\Analysis\Execution\SymbolicSizeBudget;
use PHPVerify\Analysis\Policy\AnalysisLimitsPolicy;
use PHPVerify\FunctionVerifier;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Bounds on what the analysis of one function accumulates across all paths.
 */
final class AnalysisLimitsTest extends TestCase
{
    private const string LIMIT = 'Accumulated symbolic size limit exceeded.';

    private const int MEBIBYTE = 1048576;

    #[DataProvider('exhaustingSources')]
    public function testDefaultLimitStopsBeforePhpRunsOutOfMemory(string $source): void
    {
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $result = $this->verify($source)['subject'];

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertSame(self::LIMIT, $result->message);
        self::assertLessThan(80 * self::MEBIBYTE, memory_get_peak_usage() - $before);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function exhaustingSources(): iterable
    {
        $ensures = "#[\\PHPVerify\\Ensures('true')] ";
        $long = implode(' || ', array_map(static fn (int $value): string => "\$x !== {$value}", range(0, 900)));
        $returns = implode(' ', array_map(static fn (int $value): string => "if (\$x === {$value}) { return {$value}; }", range(1, 900)));

        yield 'long postcondition at many returns' => ["#[\\PHPVerify\\Ensures('{$long}')] function subject(int \$x): int { {$returns} return 0; }"];
        yield 'long path condition' => ["{$ensures} function subject(int \$x): void { " . str_repeat("if (\$x > 0 && ({$long})) { \$y = 1; } ", 9) . '}'];
        yield 'safety conditions along one path' => ["{$ensures} function subject(int \$x): void { " . str_repeat('$y = intdiv(1000, $x * $x + 1); ', 900) . '}'];
        yield 'object state doubling with every call' => ["final class Log { public int \$n = 0; } #[\\PHPVerify\\Modifies('\$log->n')] {$ensures} function write(Log \$log): void { \$log->n = 1; } "
            . "#[\\PHPVerify\\Modifies('\$log->n')] {$ensures} function subject(Log \$log): void { " . str_repeat('write($log); ', 40) . '}'];
        yield 'long exceptional postcondition of many exceptions' => [self::exceptions($long)];
    }

    #[DataProvider('accumulations')]
    public function testEveryAccumulationIsBounded(string $source): void
    {
        self::assertSame(VerificationStatus::Verified, $this->verify($source)['subject']->status);

        $limited = $this->verify($source, new AnalysisLimitsPolicy(accumulatedLength: 700))['subject'];

        self::assertSame(VerificationStatus::Unknown, $limited->status);
        self::assertSame(self::LIMIT, $limited->message);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function accumulations(): iterable
    {
        $ensures = "#[\\PHPVerify\\Ensures('true')] ";
        $text = str_repeat('a', 400);

        yield 'values' => ["{$ensures} function subject(): void { \$a = '{$text}'; \$b = '{$text}'; }"];
        yield 'paths' => ["{$ensures} function subject(int \$x): void { " . str_repeat('if ($x > 1) { $y = 1; } ', 6) . '}'];
        yield 'postconditions' => ["#[\\PHPVerify\\Ensures('\$x === \$x && " . implode(' && ', array_fill(0, 60, '$x === $x')) . "')] function subject(int \$x): void { }"];
    }

    public function testBudgetIsRenewedForEveryFunction(): void
    {
        $function = static fn (string $name): string => "#[\\PHPVerify\\Ensures('\$result > 0')] function {$name}(int \$x): int { if (\$x > 0) { return \$x; } return 1; } ";
        $limits = new AnalysisLimitsPolicy(accumulatedLength: 700);

        $results = $this->verify(implode('', array_map($function, ['a', 'b', 'c', 'd', 'e', 'f'])), $limits);

        self::assertCount(6, $results);
        self::assertSame([VerificationStatus::Verified], array_values(array_unique(array_column($results, 'status'), SORT_REGULAR)));
    }

    public function testObligationIsRefusedBeforeItIsBuilt(): void
    {
        $obligations = new ProofObligationCollector(new SymbolicSizeBudget(new AnalysisLimitsPolicy(accumulatedLength: 10)));
        $obligations->add(ObligationEnum::ReturnCoverage, 'true');

        try {
            $obligations->assumeEstablished(ObligationEnum::IntegerSafety, 'true', 'false');
            self::fail('The limit was not enforced.');
        } catch (UnsupportedException $exception) {
            self::assertSame(self::LIMIT, $exception->getMessage());
        }

        self::assertSame(['true'], $obligations->conditions(ObligationEnum::ReturnCoverage));
        self::assertSame([], $obligations->conditions(ObligationEnum::IntegerSafety));
    }

    public function testLimitMethodCanBeOverridden(): void
    {
        $limits = new class extends AnalysisLimitsPolicy {
            public function maxAccumulatedLength(): int
            {
                return 1;
            }
        };

        self::assertSame(self::LIMIT, $this->verify("#[\\PHPVerify\\Ensures('true')] function subject(): void { \$x = 1; }", $limits)['subject']->message);
    }

    /**
     * Builds a function with many permitted exceptions, each imposing its own condition, and a caller letting them pass.
     *
     * @param string $condition Exceptional postcondition of the caller.
     * @return string Source declaring the exceptions, the callee and `subject`.
     */
    private static function exceptions(string $condition): string
    {
        $classes = $throws = '';
        foreach (range(1, 300) as $number) {
            $classes .= "class E{$number} extends \\RuntimeException {} ";
            $throws .= "#[\\PHPVerify\\Throws(E{$number}::class, ensures: '\$x === {$number}')] ";
        }

        return "{$classes} #[\\PHPVerify\\Ensures('true')] {$throws} function risky(int \$x): void { if (\$x === 1) { throw new E1(); } } "
            . "#[\\PHPVerify\\Ensures('true')] #[\\PHPVerify\\Throws(\\Exception::class, ensures: '{$condition}')] function subject(int \$x): void { " . str_repeat('risky($x); ', 6) . '}';
    }

    /**
     * Verifies a source with the given limits.
     *
     * @param string $source Declarations without the opening tag.
     * @param AnalysisLimitsPolicy $limits Limits of the analysis.
     * @return array<string, VerificationResult> Results by function name.
     */
    private function verify(string $source, AnalysisLimitsPolicy $limits = new AnalysisLimitsPolicy()): array
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $functions = new FunctionVerifier($parser, $solver, engine: new ExecutionEngine(new ExpressionCompiler(limits: $limits)));

        return array_column((new SourceVerifier($solver, $parser, $functions))->verify('<?php ' . $source), null, 'name');
    }
}
