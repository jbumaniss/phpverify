<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionEngine;
use PHPVerify\Analysis\Policy\AnalysisLimitsPolicy;
use PHPVerify\FunctionVerifier;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

final class LoopTest extends TestCase
{
    private const string COUNT_UP = <<<'PHP'
        $i = 0;
        /**
         * @invariant 0 <= $i && $i <= $n
         * @variant $n - $i
         */
        while ($i < $n) { $i++; }
        return $i;
        PHP;

    #[DataProvider('cases')]
    public function testLoops(string $requires, string $ensures, string $body, VerificationStatus $expected, ?string $message = null): void
    {
        $result = $this->verifyBody($requires, $ensures, $body);

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * @return iterable<string, array{string, string, string, VerificationStatus, 4?: string}>
     */
    public static function cases(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;

        yield 'while loop counting up' => ['$n >= 0', '$result === $n', self::COUNT_UP, $verified];
        yield 'zero iterations' => ['$n === 0', '$result === 0', self::COUNT_UP, $verified];
        yield 'wrong postcondition after a loop is unknown, not disproved' => ['$n >= 0', '$result === $n + 1', self::COUNT_UP, $unknown, 'Postconditions do not follow from the loop invariants.'];
        yield 'variable not modified by the loop keeps its value' => ['$n >= 0', '$result === 5', <<<'PHP'
            $k = 5; $i = 0;
            /** @invariant $i <= $n @variant $n - $i */
            while ($i < $n) { $i++; }
            return $k;
            PHP, $verified];
        yield 'sum of a series' => ['$n >= 0 && $n <= 1000', '2 * $result === $n * ($n - 1)', <<<'PHP'
            $sum = 0; $i = 0;
            /**
             * @invariant 0 <= $i && $i <= $n
             * @invariant 2 * $sum === $i * ($i - 1)
             * @variant $n - $i
             */
            while ($i < $n) { $sum += $i; $i++; }
            return $sum;
            PHP, $verified];
        yield 'effects of a condition are kept on exit' => ['$n >= 0 && $n < 1000', '$result === $n + 1', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i++ < $n) { }
            return $i;
            PHP, $verified];
        yield 'effects of a condition are kept in the body' => ['$n >= 1 && $n < 1000', '$result === $n', <<<'PHP'
            $i = 0; $last = 0;
            /** @invariant 0 <= $i && $i <= $n && $last === $i @variant $n - $i */
            while (++$i <= $n) { $last = $i; }
            return $last;
            PHP, $verified];
        yield 'return inside the loop' => ['$n >= 0', '$result === 5 || ($n <= 5 && $result === -1)', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n && $i <= 5 @variant $n - $i */
            while ($i < $n) { if ($i === 5) { return $i; } $i++; }
            return -1;
            PHP, $verified];
        yield 'loop condition false on entry' => ['$n < 0', '$result === 0', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= \max($n, 0) @variant $n - $i */
            while ($i < $n) { $i++; }
            return $i;
            PHP, $verified];

        yield 'invariant not established on entry' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant 1 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) { $i++; }
            return $i;
            PHP, $unknown, 'Cannot establish loop invariant initialization.'];
        yield 'invariant not preserved' => ['$n >= 0 && $n < 1000', '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) { $i += 2; }
            return $i;
            PHP, $unknown, 'Cannot establish loop invariant preservation.'];
        yield 'loop without a measure' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n */
            while ($i < $n) { $i++; }
            return $i;
            PHP, $unknown, 'Cannot establish termination.'];
        yield 'measure that does not decrease' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $i */
            while ($i < $n) { $i++; }
            return $i;
            PHP, $unknown, 'Cannot establish termination.'];
        yield 'measure that may be negative' => ['$n >= -5 && $n <= 100', '$result === -5', <<<'PHP'
            $i = $n;
            /** @invariant -5 <= $i && $i <= $n @variant $i */
            while ($i > -5) { $i--; }
            return $i;
            PHP, $unknown, 'Cannot establish termination.'];
        yield 'measure bounded below by zero' => ['$n >= -5 && $n <= 100', '$result === -5', <<<'PHP'
            $i = $n;
            /** @invariant -5 <= $i && $i <= $n @variant $i + 5 */
            while ($i > -5) { $i--; }
            return $i;
            PHP, $verified];
        yield 'measure that is not an integer' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $i < $n */
            while ($i < $n) { $i++; }
            return $i;
            PHP, $unknown, 'Expected Int, got Bool.'];
        yield 'measure that may be undefined' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i + 0 / $n */
            while ($i < $n) { $i++; }
            return $i;
            PHP, $unknown, 'Cannot establish contract well-definedness.'];
        yield 'invariant reading a variable without a value' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant $j <= $n @variant $n - $i */
            while ($i < $n) { $i++; $j = $i; }
            return $i;
            PHP, $unknown, 'Cannot establish variable initialization.'];
        yield 'variable first assigned in the loop has no value after it' => ['$n > 0', '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) { $i++; $last = $i; }
            return $last;
            PHP, $unknown, 'Cannot establish variable initialization.'];
        yield 'variable first assigned in an iteration is usable within it' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) { $next = $i + 1; $i = $next; }
            return $i;
            PHP, $verified];
        yield 'type change of a modified variable' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0; $flag = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) { $i++; $flag = $i > 1; }
            return $i;
            PHP, $unknown, 'changes from Int to Bool'];
        yield 'modified values stay within the integer domain' => ['$n >= 0', '$result <= 9223372036854775807 && $result >= -9223372036854775807 - 1', <<<'PHP'
            $i = 0; $x = $n;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) { $i++; if ($x > 0) { $x--; } }
            return $x;
            PHP, $verified];
        yield 'modified values are unknown beyond the invariant' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0; $x = $n;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) { $i++; if ($x > 0) { $x--; } }
            return $x;
            PHP, $unknown, 'Postconditions do not follow from the loop invariants.'];
        yield 'overflow inside the loop' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0; $x = 1;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) { $i++; $x = $x * 2; }
            return $i;
            PHP, $unknown, 'Cannot establish integer safety.'];
        yield 'invariant using a parameter reassigned before the loop' => ['$n >= 0 && $n < 100', '$result === $n + 1', <<<'PHP'
            $n = $n + 1; $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) { $i++; }
            return $i;
            PHP, $verified];
        yield 'non-doc comment is not an annotation' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0;
            /* @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) { $i++; }
            return $i;
            PHP, $unknown, 'Cannot establish termination.'];
        yield 'annotation continued on the next line' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0;
            /**
             * @invariant 0 <= $i
             *     && $i <= $n
             * @variant $n
             *     - $i
             */
            while ($i < $n) { $i++; }
            return $i;
            PHP, $verified];
        yield 'two measures' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i @variant $n */
            while ($i < $n) { $i++; }
            return $i;
            PHP, $unknown, 'A loop declares at most one @variant.'];
        yield 'annotation without an expression' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant @variant $n - $i */
            while ($i < $n) { $i++; }
            return $i;
            PHP, $unknown, 'Loop annotation @invariant requires an expression.'];
        yield 'other tags are ignored' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0;
            /**
             * Counts up.
             * @see somewhere
             * @invariant 0 <= $i && $i <= $n
             * @variant $n - $i
             */
            while ($i < $n) { $i++; }
            return $i;
            PHP, $verified];
        yield 'annotation with an update' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant $i++ <= $n @variant $n - $i */
            while ($i < $n) { $i++; }
            return $i;
            PHP, $unknown, 'Unsupported update in an expression evaluated without side effects'];
    }

    public function testCallInsideLoopUsesCalleeContract(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Requires('$x >= 0 && $x < 1000')]
            #[\PHPVerify\Ensures('$result === $x + 1')]
            function inc(int $x): int { return $x + 1; }

            #[\PHPVerify\Requires('$n >= 0 && $n <= 1000')]
            #[\PHPVerify\Ensures('$result === $n')]
            function count_to(int $n): int {
                $i = 0;
                /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
                while ($i < $n) { $i = inc($i); }
                return $i;
            }
            PHP;
        $results = (new SourceVerifier($this->solver()))->verify($source);

        self::assertSame(VerificationStatus::Verified, $results[1]->status, $results[1]->message);
    }

    public function testLoopsNeedLoopContracts(): void
    {
        $nodes = (new ParserFactory())->createForHostVersion()->parse('<?php $i = 0; while ($i < 3) { $i++; } return $i;') ?? [];

        $this->expectException(UnsupportedException::class);
        $this->expectExceptionMessage('Unsupported loop: no loop contracts are available.');

        (new ExecutionEngine())->analyse(array_values(array_filter($nodes, static fn ($node): bool => $node instanceof Stmt)), [], SortEnum::Int);
    }

    public function testExplorationLimitInsideLoopIsUnknown(): void
    {
        $limits = new AnalysisLimitsPolicy(steps: 4);
        $parser = (new ParserFactory())->createForHostVersion();
        $verifier = new FunctionVerifier($parser, $this->solver(), engine: new ExecutionEngine(new ExpressionCompiler(limits: $limits)));
        $source = '<?php #[\PHPVerify\Requires(\'$n >= 0\')] #[\PHPVerify\Ensures(\'$result === $n\')] function f(int $n): int { '
            . self::COUNT_UP . ' }';
        $function = (new NodeFinder())->findFirstInstanceOf($parser->parse($source) ?? [], Stmt\Function_::class);
        self::assertInstanceOf(Stmt\Function_::class, $function);

        $result = $verifier->verify($function);

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('Control-flow exploration limit exceeded.', $result->message);
    }

    /**
     * Each specification is checked against PHP execution, then verified for every input.
     */
    #[DataProvider('differentialCases')]
    public function testSpecificationAgreesWithPhp(string $requires, string $ensures, string $body, \Closure $specification): void
    {
        $function = eval('return static function (int $n): int { ' . $body . ' };');
        foreach ([0, 1, 2, 7, 30] as $n) {
            self::assertTrue($specification($n, $function($n)), "Specification fails for PHP with n = {$n}.");
        }

        $result = $this->verifyBody($requires, $ensures, $body);
        self::assertSame(VerificationStatus::Verified, $result->status, $result->message);
    }

    /**
     * @return iterable<string, array{string, string, string, \Closure(int, int): bool}>
     */
    public static function differentialCases(): iterable
    {
        yield 'count up' => ['$n >= 0', '$result === $n', self::COUNT_UP, static fn (int $n, int $result): bool => $result === $n];
        yield 'sum of a series' => ['$n >= 0 && $n <= 1000', '2 * $result === $n * ($n - 1)', <<<'PHP'
            $sum = 0; $i = 0;
            /** @invariant 0 <= $i && $i <= $n && 2 * $sum === $i * ($i - 1) @variant $n - $i */
            while ($i < $n) { $sum += $i; $i++; }
            return $sum;
            PHP, static fn (int $n, int $result): bool => 2 * $result === $n * ($n - 1)];
        yield 'post-increment condition' => ['$n >= 0 && $n < 1000', '$result === $n + 1', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i++ < $n) { }
            return $i;
            PHP, static fn (int $n, int $result): bool => $result === $n + 1];
    }

    private function verifyBody(string $requires, string $ensures, string $body): VerificationResult
    {
        $source = "<?php #[\\PHPVerify\\Requires('{$requires}')] #[\\PHPVerify\\Ensures('{$ensures}')] function subject(int \$n): int { {$body} }";
        $results = (new SourceVerifier($this->solver()))->verify($source);

        self::assertCount(1, $results);

        return $results[0];
    }

    private function solver(): Z3Solver
    {
        return new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
    }
}
