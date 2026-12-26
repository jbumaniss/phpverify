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
        yield 'loop without a measure and without a path back to the head' => ['$n >= 1', '$result === 0', <<<'PHP'
            $i = 0;
            /** @invariant $i === 0 */
            while ($i < $n) { return $i; }
            return -1;
            PHP, $verified];
        yield 'loop without a measure left at the first break' => ['$n >= 0', '$result === 0', <<<'PHP'
            $i = 0;
            /** @invariant $i === 0 */
            while (true) { break; }
            return $i;
            PHP, $verified];
        yield 'loop without a measure whose path back is unreachable' => ['$n >= 0', '$result === 0', <<<'PHP'
            $i = 0;
            /** @invariant $i === 0 */
            while ($i < $n) { if ($i === 0) { break; } $i++; }
            return $i;
            PHP, $verified];
        yield 'variable first assigned in the loop keeps its value at a break' => ['$n >= 1 && $n < 1000', '$result === 3 || ($n <= 3 && $result === -1)', <<<'PHP'
            $i = 0; $found = -1;
            /** @invariant 0 <= $i && $i <= $n && $i <= 3 && $found === -1 @variant $n - $i */
            while ($i < $n) { $candidate = $i; if ($candidate === 3) { $found = $candidate; break; } $i++; }
            return $found;
            PHP, $verified];
        yield 'variable first assigned in a break path is usable after the loop on that path' => ['$n >= 4 && $n < 1000', '$result === 3', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= 3 @variant $n - $i */
            while (true) { if ($i === 3) { $last = $i; break; } $i++; }
            return $last;
            PHP, $verified];
        yield 'variable first assigned by the condition keeps its value on exit' => ['$n >= 0 && $n < 1000', '$result === $n + 1', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while (($j = $i + 1) <= $n) { $i = $j; }
            return $j;
            PHP, $verified];
        yield 'assignment only in an else branch is a change of the loop' => ['$n >= 1 && $n < 1000', '$result === 1', <<<'PHP'
            $i = 0; $x = 1;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) { if ($i < 0) { $i++; } else { $x = 0; $i++; } }
            return $x;
            PHP, $unknown, 'Postconditions do not follow from the loop invariants.'];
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
            PHP, $unknown, 'Cannot establish operation safety.'];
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

    #[DataProvider('jumpCases')]
    public function testJumpsAndNesting(string $requires, string $ensures, string $body, VerificationStatus $expected, ?string $message = null): void
    {
        $result = $this->verifyBody($requires, $ensures, $body, 'int $n, int $m');

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * @return iterable<string, array{string, string, string, VerificationStatus, 4?: string}>
     */
    public static function jumpCases(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;
        $bounded = '$n >= 0 && $n <= 100 && $m >= 0 && $m <= 100';

        yield 'break leaves an unconditional loop' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while (true) { if ($i >= $n) { break; } $i++; }
            return $i;
            PHP, $verified];
        yield 'break needs no decrease' => ['$n >= 0', '$result === \min($n, 3)', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n && $i <= 3 @variant $n - $i */
            while ($i < $n) { if ($i === 3) { break; } $i++; }
            return $i;
            PHP, $verified];
        yield 'break state need not satisfy the invariant' => ['$n >= 0 && $n < 1000', '$result === -1 || $result === $n', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) { if ($i === 7) { $i = -1; break; } $i++; }
            return $i;
            PHP, $verified];
        yield 'continue must decrease the measure' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) { if ($i === 2) { continue; } $i++; }
            return $i;
            PHP, $unknown, 'Cannot establish termination.'];
        yield 'continue must preserve the invariant' => ['$n >= 0 && $n < 1000', '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) { $i++; if ($i === 2) { $i = $n + 1; continue; } }
            return $i;
            PHP, $unknown, 'Cannot establish loop invariant preservation.'];
        yield 'continue after progress' => ['$n >= 0 && $n < 1000', '$result >= 0 && $result <= $n', <<<'PHP'
            $i = 0; $odd = 0;
            /** @invariant 0 <= $i && $i <= $n && 0 <= $odd && $odd <= $i @variant $n - $i */
            while ($i < $n) { $i++; if ($i % 2 === 0) { continue; } $odd++; }
            return $odd;
            PHP, $verified];
        yield 'nested loops' => [$bounded, '$result === $n * $m', <<<'PHP'
            $total = 0; $i = 0;
            /** @invariant 0 <= $i && $i <= $n && $total === $i * $m @variant $n - $i */
            while ($i < $n) {
                $j = 0;
                /** @invariant 0 <= $j && $j <= $m && $total === $i * $m + $j @variant $m - $j */
                while ($j < $m) { $total++; $j++; }
                $i++;
            }
            return $total;
            PHP, $verified];
        yield 'variables modified only by an inner loop are abstracted in the outer loop' => [$bounded . ' && $n >= 1 && $m >= 1', '$result === 0', <<<'PHP'
            $flag = 0; $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) {
                $j = 0;
                /** @invariant 0 <= $j && $j <= $m @variant $m - $j */
                while ($j < $m) { $flag = 1; $j++; }
                $i++;
            }
            return $flag;
            PHP, $unknown, 'Postconditions do not follow from the loop invariants.'];
        yield 'break leaves only the inner loop' => [$bounded, '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) {
                $j = 0;
                /** @invariant 0 <= $j && $j <= $m @variant $m - $j */
                while ($j < $m) { if ($j === 1) { break; } $j++; }
                $i++;
            }
            return $i;
            PHP, $verified];
        yield 'break 2 leaves both loops' => [$bounded . ' && $m >= 1', '$result === \min($n, 1)', <<<'PHP'
            $i = 0;
            /** @invariant $i === 0 @variant $n - $i */
            while ($i < $n) {
                $i++;
                $j = 0;
                /** @invariant 0 <= $j && $j <= $m @variant $m - $j */
                while ($j < $m) { break 2; }
            }
            return $i;
            PHP, $verified];
        yield 'continue 2 returns to the outer head' => [$bounded, '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) {
                $i++;
                $j = 0;
                /** @invariant 0 <= $j && $j <= $m @variant $m - $j */
                while ($j < $m) { $j++; continue 2; }
            }
            return $i;
            PHP, $verified];
        yield 'continue 2 is checked against the outer measure' => [$bounded, '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) {
                $j = 0;
                /** @invariant 0 <= $j && $j <= $m @variant $m - $j */
                while ($j < $m) { $j++; continue 2; }
                $i++;
            }
            return $i;
            PHP, $unknown, 'Cannot establish termination.'];
        yield 'break beyond the enclosing loops' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) { $i++; if ($i > 5) { break 2; } }
            return $i;
            PHP, $unknown, 'Unsupported break 2: only 1 enclosing loops or switches.'];
        yield 'continue outside a loop' => ['$n >= 0', '$result === $n', 'continue; return $n;', $unknown, 'Unsupported continue 1: only 0 enclosing loops or switches.'];
        yield 'break with a non-literal level' => ['$n >= 0', '$result === $n', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            while ($i < $n) { $i++; break $m; }
            return $i;
            PHP, $unknown, 'Unsupported break level'];
    }

    #[DataProvider('forAndDoWhileCases')]
    public function testForAndDoWhile(string $requires, string $ensures, string $body, VerificationStatus $expected, ?string $message = null): void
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
    public static function forAndDoWhileCases(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;
        $forCount = <<<'PHP'
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            for ($i = 0; $i < $n; $i++) { }
            return $i;
            PHP;
        $doWhile = <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && ($i === 0 || $i < $n) @variant $n - $i */
            do { $i++; } while ($i < $n);
            return $i;
            PHP;

        yield 'for loop' => ['$n >= 0', '$result === $n', $forCount, $verified];
        yield 'for loop with a wrong postcondition' => ['$n >= 0', '$result === $n - 1', $forCount, $unknown, 'Postconditions do not follow from the loop invariants.'];
        yield 'for initializer runs before the invariant is checked' => ['$n >= 0', '$result === $n', <<<'PHP'
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            for ($i = 0; $i < $n; $i++) { }
            return $i;
            PHP, $verified];
        yield 'for initializer that does not establish the invariant' => ['$n >= 0', '$result === $n', <<<'PHP'
            /** @invariant 1 <= $i && $i <= $n @variant $n - $i */
            for ($i = 0; $i < $n; $i++) { }
            return $i;
            PHP, $unknown, 'Cannot establish loop invariant initialization.'];
        yield 'for step runs after continue' => ['$n >= 0', '$result === $n', <<<'PHP'
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            for ($i = 0; $i < $n; $i++) { if ($i % 2 === 0) { continue; } }
            return $i;
            PHP, $verified];
        yield 'for step does not run after break' => ['$n >= 0', '$result === \min($n, 3)', <<<'PHP'
            /** @invariant 0 <= $i && $i <= $n && $i <= 3 @variant $n - $i */
            for ($i = 0; $i < $n; $i++) { if ($i === 3) { break; } }
            return $i;
            PHP, $verified];
        yield 'for step does not run after break, wrong postcondition' => ['$n >= 4', '$result === 4', <<<'PHP'
            /** @invariant 0 <= $i && $i <= $n && $i <= 3 @variant $n - $i */
            for ($i = 0; $i < $n; $i++) { if ($i === 3) { break; } }
            return $i;
            PHP, $unknown];
        yield 'every for condition expression is evaluated' => ['$n >= 0 && $n < 1000', '$result === $n + 11', <<<'PHP'
            /** @invariant 0 <= $i && $i <= $n && $j === 10 + $i @variant $n - $i */
            for ($i = 0, $j = 10; $j++, $i < $n; $i++) { }
            return $j;
            PHP, $verified];
        yield 'for step with several expressions' => ['$n >= 0 && $n <= 1000', '2 * $result === $n * ($n - 1)', <<<'PHP'
            /** @invariant 0 <= $i && $i <= $n && 2 * $sum === $i * ($i - 1) @variant $n - $i */
            for ($i = 0, $sum = 0; $i < $n; $sum += $i, $i++) { }
            return $sum;
            PHP, $verified];
        yield 'for loop without a condition left by break' => ['$n >= 0', '$result === $n', <<<'PHP'
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            for ($i = 0; ; $i++) { if ($i >= $n) { break; } }
            return $i;
            PHP, $verified];
        yield 'for loop without a condition never ends' => ['$n >= 0', '$result === $n', <<<'PHP'
            /** @invariant 0 <= $i @variant $n - $i */
            for ($i = 0; ; ) { }
            return $i;
            PHP, $unknown, 'Cannot establish termination.'];
        yield 'for condition that is not Boolean' => ['$n >= 0', '$result === $n', <<<'PHP'
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            for ($i = 0; $n - $i; $i++) { }
            return $i;
            PHP, $unknown, 'Expected Bool, got Int.'];

        yield 'initializers of a nested for loop are changes of the outer loop' => ['$n >= 0 && $n <= 100', '$result === 7 || ($n === 0 && $result === 0)', <<<'PHP'
            $k = 0;
            /** @invariant 0 <= $i && $i <= $n && (($i === 0 && $k === 0) || $k === 7) @variant $n - $i */
            for ($i = 0; $i < $n; $i++) {
                /** @invariant 0 <= $j && $j <= 2 && $k === 7 @variant 2 - $j */
                for ($k = 7, $j = 0; $j < 2; $j++) { }
            }
            return $k;
            PHP, $verified];
        yield 'do-while body runs before the condition' => ['$n <= 0', '$result === 1', $doWhile, $verified];
        yield 'do-while loop' => ['$n >= -5', '$result === \max($n, 1)', $doWhile, $verified];
        yield 'do-while loop with a wrong postcondition' => ['$n <= 0', '$result === 0', $doWhile, $unknown, 'Postconditions do not follow from the loop invariants.'];
        yield 'do-while invariant holds before the body' => ['$n >= 0 && $n < 1000', '$result >= 1', <<<'PHP'
            $i = 0;
            /** @invariant 1 <= $i && $i <= $n @variant $n - $i */
            do { $i++; } while ($i < $n);
            return $i;
            PHP, $unknown, 'Cannot establish loop invariant initialization.'];
        yield 'effects of a do-while condition are kept on exit' => ['$n >= 0 && $n < 1000', '$result === $n + 1', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
            do { } while ($i++ < $n);
            return $i;
            PHP, $verified];
        yield 'do-while continue evaluates the condition' => ['$n === 1', '$result === 0', <<<'PHP'
            $i = 0; $k = 0;
            /** @invariant $i === 0 && $k === 0 @variant $n - $i */
            do { $i++; if ($i < 3) { continue; } $k++; } while ($i < $n);
            return $k;
            PHP, $verified];
        yield 'do-while continue evaluates the condition, wrong postcondition' => ['$n === 1', '$result === 1', <<<'PHP'
            $i = 0; $k = 0;
            /** @invariant $i === 0 && $k === 0 @variant $n - $i */
            do { $i++; if ($i < 3) { continue; } $k++; } while ($i < $n);
            return $k;
            PHP, $unknown];
        yield 'do-while measure checked after the condition' => ['$n >= 0', '$result === \max($n, 1)', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && ($i === 0 || $i < $n) @variant $i */
            do { $i++; } while ($i < $n);
            return $i;
            PHP, $unknown, 'Cannot establish termination.'];
        yield 'variable first assigned in a do-while body keeps its value on exit' => ['$n >= 1 && $n < 1000', '$result === $n - 1', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i < $n @variant $n - $i */
            do { $last = $i; $i++; } while ($i < $n);
            return $last;
            PHP, $verified];
        yield 'break leaves a do-while loop' => ['$n >= 0', '$result === 3', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && $i <= 2 @variant 3 - $i */
            do { $i++; if ($i === 3) { break; } } while (true);
            return $i;
            PHP, $verified];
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
     * Each specification is checked against PHP execution for inputs satisfying its precondition, then verified for every such input.
     *
     * @param list<int> $inputs Values of $n satisfying the precondition.
     */
    #[DataProvider('differentialCases')]
    public function testSpecificationAgreesWithPhp(string $requires, string $ensures, string $body, \Closure $specification, array $inputs = [0, 1, 2, 7, 30]): void
    {
        $function = eval('return static function (int $n): int { ' . $body . ' };');
        foreach ($inputs as $n) {
            self::assertTrue($specification($n, $function($n)), "Specification fails for PHP with n = {$n}.");
        }

        $result = $this->verifyBody($requires, $ensures, $body);
        self::assertSame(VerificationStatus::Verified, $result->status, $result->message);
    }

    /**
     * @return iterable<string, array{string, string, string, \Closure(int, int): bool, 4?: list<int>}>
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
        yield 'for loop with several conditions' => ['$n >= 0 && $n < 1000', '$result === $n + 11', <<<'PHP'
            /** @invariant 0 <= $i && $i <= $n && $j === 10 + $i @variant $n - $i */
            for ($i = 0, $j = 10; $j++, $i < $n; $i++) { }
            return $j;
            PHP, static fn (int $n, int $result): bool => $result === $n + 11];
        yield 'for loop with continue' => ['$n >= 0 && $n < 1000', '$result === \\intdiv($n, 2)', <<<'PHP'
            $odd = 0;
            /** @invariant 0 <= $i && $i <= $n && $odd === \intdiv($i, 2) @variant $n - $i */
            for ($i = 0; $i < $n; $i++) { if ($i % 2 === 0) { continue; } $odd++; }
            return $odd;
            PHP, static fn (int $n, int $result): bool => $result === intdiv($n, 2)];
        yield 'do-while loop' => ['$n >= -5 && $n < 1000', '$result === \\max($n, 1)', <<<'PHP'
            $i = 0;
            /** @invariant 0 <= $i && ($i === 0 || $i < $n) @variant $n - $i */
            do { $i++; } while ($i < $n);
            return $i;
            PHP, static fn (int $n, int $result): bool => $result === max($n, 1), [-5, -1, 0, 1, 2, 7, 30]];
        yield 'nested loops with break' => ['$n >= 0 && $n <= 100', '$result === $n * \\min($n, 2)', <<<'PHP'
            $total = 0;
            /** @invariant 0 <= $i && $i <= $n && $total === $i * \min($n, 2) @variant $n - $i */
            for ($i = 0; $i < $n; $i++) {
                /** @invariant 0 <= $j && $j <= 2 && $j <= $n && $total === $i * \min($n, 2) + $j @variant $n - $j */
                for ($j = 0; $j < $n; $j++) { if ($j === 2) { break; } $total++; }
            }
            return $total;
            PHP, static fn (int $n, int $result): bool => $result === $n * min($n, 2)];
    }

    private function verifyBody(string $requires, string $ensures, string $body, string $parameters = 'int $n'): VerificationResult
    {
        $source = "<?php #[\\PHPVerify\\Requires('{$requires}')] #[\\PHPVerify\\Ensures('{$ensures}')] function subject({$parameters}): int { {$body} }";
        $results = (new SourceVerifier($this->solver()))->verify($source);

        self::assertCount(1, $results);

        return $results[0];
    }

    private function solver(): Z3Solver
    {
        return new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
    }
}
