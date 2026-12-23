<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * isset(), empty() and ??, which read variables only where their initialization is established.
 */
final class PresenceTest extends TestCase
{
    #[DataProvider('cases')]
    public function testPresence(string $source, VerificationStatus $expected, ?string $message = null): void
    {
        $result = $this->verify($source);

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * @return iterable<string, array{string, VerificationStatus, 2?: string}>
     */
    public static function cases(): iterable
    {
        $verified = VerificationStatus::Verified;
        $disproved = VerificationStatus::Disproved;
        $unknown = VerificationStatus::Unknown;
        $potential = 'Cannot establish whether $y is initialized.';
        $safety = 'Cannot establish operation safety.';

        yield 'isset of an int parameter' => [self::fn('int', 'return isset($x);', '$result === true'), $verified];
        yield 'isset of a nullable parameter' => [self::fn('?int', 'return isset($x);', '$result === ($x !== null)'), $verified];
        yield 'isset of a nullable parameter may be false' => [self::fn('?int', 'return isset($x);', '$result === true'), $disproved];
        yield 'isset of a never assigned variable' => [self::fn('int', 'return isset($y);', '$result === false'), $verified];
        yield 'isset after unset' => [self::fn('int', '$y = 1; unset($y); return isset($y);', '$result === false'), $verified];
        yield 'isset of a local holding null' => [self::fn('int', '$y = null; return isset($y);', '$result === false'), $verified];
        yield 'isset of several variables' => [self::fn('?int', '$y = 1; return isset($x, $y);', '$result === ($x !== null)'), $verified];
        yield 'isset of several variables with an absent one' => [self::fn('int', 'return isset($x, $y);', '$result === false'), $verified];
        yield 'isset after assignment on every branch' => [self::fn('int', 'if ($x > 0) { $y = 1; } else { $y = 2; } return isset($y);', '$result === true'), $verified];
        yield 'isset per branch' => [self::fn('int', 'if ($x > 0) { $y = 1; } return isset($y);', '$result === ($x > 0)'), $verified];
        yield 'isset of a variable assigned in a loop is unknown' => [self::fn('int', <<<'PHP'
            $i = 0;
            /** @invariant $i >= 0 && $i <= 3 @variant 3 - $i */
            while ($i < 3) { $y = $i; $i++; }
            return isset($y);
            PHP, 'true'), $unknown, $potential];
        yield 'isset of a variable not modified by a loop' => [self::fn('int', <<<'PHP'
            $i = 0; $y = 7;
            /** @invariant $i >= 0 && $i <= 3 @variant 3 - $i */
            while ($i < 3) { $i++; }
            return isset($y);
            PHP, '$result === true'), $verified];
        yield 'isset inside a loop of a variable it assigns is unknown' => [self::fn('int', <<<'PHP'
            $i = 0; $n = 0;
            /** @invariant $i >= 0 && $i <= 3 && $n >= 0 && $n <= $i @variant 3 - $i */
            while ($i < 3) { if (isset($y)) { $n++; } $y = $i; $i++; }
            return $n;
            PHP, 'true'), $unknown, $potential];
        yield 'isset of a superglobal is unknown' => [self::fn('int', 'return isset($GLOBALS);', 'true'), $unknown, 'Unsupported operand of a presence test'];
        yield 'empty of zero' => [self::fn('int', 'return empty($x);', '$result === ($x === 0)'), $verified];
        yield 'empty of a Boolean' => [self::fnTyped('bool $b', 'bool', 'return empty($b);', '$result === !$b'), $verified];
        yield 'empty of a nullable value' => [self::fn('?int', 'return empty($x);', '$result === ($x === null || $x === 0)'), $verified];
        yield 'empty of an absent variable' => [self::fn('int', 'return empty($y);', '$result === true'), $verified];
        yield 'empty of null' => [self::fn('int', '$y = null; return empty($y);', '$result === true'), $verified];
        yield 'empty of a potential variable is unknown' => [self::fn('int', <<<'PHP'
            $i = 0;
            /** @invariant $i >= 0 && $i <= 3 @variant 3 - $i */
            while ($i < 3) { $y = $i; $i++; }
            return empty($y);
            PHP, 'true'), $unknown, $potential];
        yield 'coalescing a nullable parameter to an int' => [self::fnTyped('?int $x', 'int', 'return $x ?? 5;', '($x === null && $result === 5) || ($x !== null && $result === $x)'), $verified];
        yield 'coalescing to null keeps the nullable type' => [self::fnTyped('?int $x', '?int', 'return $x ?? null;', '$result === $x'), $verified];
        yield 'coalescing an absent variable' => [self::fn('int', 'return $y ?? 3;', '$result === 3'), $verified];
        yield 'coalescing an unset variable' => [self::fn('int', '$y = 1; unset($y); return $y ?? $x;', '$result === $x'), $verified];
        yield 'coalescing a non-null value' => [self::fn('int', 'return $x ?? 3;', '$result === $x'), $verified];
        yield 'coalescing null' => [self::fn('int', 'return null ?? $x;', '$result === $x'), $verified];
        yield 'coalescing a potential variable is unknown' => [self::fn('int', <<<'PHP'
            $i = 0;
            /** @invariant $i >= 0 && $i <= 3 @variant 3 - $i */
            while ($i < 3) { $y = $i; $i++; }
            return $y ?? 0;
            PHP, 'true'), $unknown, $potential];
        yield 'right operand is not evaluated for a set value' => [self::fn('int', 'return $x ?? intdiv(1, 0);', '$result === $x'), $verified];
        yield 'right operand must be safe where it is evaluated' => [self::fnTyped('?int $x', 'int', 'return $x ?? intdiv(1, 0);', 'true'), $unknown];
        yield 'right operand is safe where guarded' => [self::fnTyped('?int $x', 'int', 'return $x ?? intdiv(10, 2);', '$x !== null || $result === 5'), $verified];
        yield 'undefined right operand is conservatively unknown' => [self::fn('int', 'return $x ?? $z;', 'true'), VerificationStatus::Unknown, 'Cannot establish variable initialization.'];
        yield 'coalescing unrelated types is unknown' => [self::fnTyped('?int $x', 'int', 'return $x ?? true;', 'true'), $unknown, 'Unsupported null coalescing of Int and Bool.'];
        yield 'update in the right operand is unknown' => [self::fnTyped('?int $x', 'int', 'return $x ?? ($y = 1);', 'true'), $unknown, 'Unsupported update or call in Expr_BinaryOp_Coalesce'];
        yield 'coalescing in a contract' => [self::fnTyped('?int $x', '?int', 'return $x;', '($result ?? 0) === ($x ?? 0)'), $verified];
        yield 'isset of a result in a contract' => [self::fnTyped('?int $x', '?int', 'return $x;', 'isset($result) === isset($x)'), $verified];
        yield 'isset of an unbound name in a contract is unknown' => [self::fn('int', 'return $x;', 'isset($y)'), $unknown, $potential];
        yield 'isset of an element of an absent variable' => [self::fn('int', 'return isset($y[$x]);', '$result === false'), $verified];
        yield 'isset requires a safe offset of an absent variable' => [self::fn('int', 'return isset($y[intdiv(1, 0)]);', 'true'), $unknown, $safety];
        yield 'isset requires a safe division offset of an absent variable' => [self::fn('int', 'return isset($y[1 / 0]);', 'true'), $unknown, $safety];
        yield 'isset requires a safe nested offset of an absent variable' => [self::fn('int', 'return isset($y[0][intdiv(1, 0)]);', 'true'), $unknown, $safety];
        yield 'isset requires a safe offset of an existing array' => [self::fn('int', '$a = [1]; return isset($a[intdiv(1, 0)]);', 'true'), $unknown, $safety];
        yield 'isset with an offset safe by precondition' => [self::fnTyped('int $x', 'bool', 'return isset($y[intdiv(1, $x)]);', '$result === false', '$x !== 0'), $verified];
        yield 'isset with an offset unsafe at zero' => [self::fnTyped('int $x', 'bool', 'return isset($y[intdiv(1, $x)]);', '$result === false', '$x >= 0'), $unknown, $safety];
        yield 'isset stops at the first unset argument' => [self::fn('int', 'return isset($y, $z[intdiv(1, 0)]);', '$result === false'), $verified];
        yield 'isset evaluates arguments after a set one' => [self::fn('int', 'return isset($x, $z[intdiv(1, 0)]);', 'true'), $unknown, $safety];
        yield 'isset evaluates arguments after a possibly set one' => [self::fn('?int', 'return isset($x, $z[intdiv(1, 0)]);', 'true'), $unknown, $safety];
        yield 'isset with an unsafe offset on an unreachable path' => [self::fn('int', 'if ($x > 0 && $x < 0) { return isset($y[intdiv(1, 0)]); } return true;', '$result === true'), $verified];
        yield 'empty requires a safe offset of an absent variable' => [self::fn('int', 'return empty($y[intdiv(1, 0)]);', 'true'), $unknown, $safety];
        yield 'empty of an element of an absent variable' => [self::fn('int', 'return empty($y[$x]);', '$result === true'), $verified];
        yield 'coalescing requires a safe offset of an absent variable' => [self::fn('int', 'return $y[intdiv(1, 0)] ?? 7;', 'true'), $unknown, $safety];
        yield 'coalescing an element of an absent variable' => [self::fn('int', 'return $y[$x] ?? 7;', '$result === 7'), $verified];
        yield 'coalescing requires a safe offset of an existing array' => [self::fn('int', '$a = [1]; return $a[intdiv(1, 0)] ?? 7;', 'true'), $unknown, $safety];
        yield 'presence test of a nullable array is unknown' => ["<?php\n/** @param ?list<int> \$a */\n#[\\PHPVerify\\Ensures('true')]\nfunction subject(?array \$a): bool { return isset(\$a[0]); }\n", $unknown, 'Unsupported offset test of ?array'];
    }

    public function testCalleeContractDoesNotSeeCallerVariables(): void
    {
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Requires('isset($y)')]
            #[\PHPVerify\Ensures('$result === $a')]
            function callee(int $a): int { return $a; }
            #[\PHPVerify\Ensures('$result === 1')]
            function caller(int $a): int { $y = 1; return callee(1); }
            PHP;

        $results = (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))->verify($source);

        self::assertSame(VerificationStatus::Unknown, $results[1]->status, $results[1]->message);
        self::assertStringContainsString('callee is unknown', $results[1]->message);
    }

    /**
     * @param list<int|null> $inputs Arguments to try.
     */
    #[DataProvider('phpCases')]
    public function testModelAgreesWithPhp(string $body, array $inputs): void
    {
        // Fixed test bodies, mirroring PhpExecutionComparisonTest: PHP executes the same function the model verifies.
        $function = eval("return static function (?int \$x): int { {$body} };");
        $outputs = array_map(static fn (?int $input): int => $function($input), $inputs);
        $ensures = implode(' || ', array_map(
            static fn (?int $input, int $output): string => '($x === ' . var_export($input, true) . " && \$result === {$output})",
            $inputs,
            $outputs,
        ));

        self::assertSame(VerificationStatus::Verified, $this->verify(self::fnTyped('?int $x', 'int', $body, $ensures, self::domain($inputs)))->status);
    }

    /**
     * @return iterable<string, array{string, list<int|null>}>
     */
    public static function phpCases(): iterable
    {
        $inputs = [null, 0, 5, -3];

        yield 'isset and empty' => ['$r = 0; if (isset($x)) { $r = $r + 1; } if (empty($x)) { $r = $r + 2; } return $r;', $inputs];
        yield 'coalescing' => ['return $x ?? 7;', $inputs];
        yield 'coalescing after unset' => ['$y = $x; unset($y); return $y ?? 9;', $inputs];
        yield 'coalescing a branch-assigned variable' => ['if ($x === 0) { $y = 4; } else { $y = null; } return $y ?? 1;', $inputs];
        yield 'isset per branch' => ['if ($x !== null) { $y = $x; } if (isset($y)) { return 1; } return 0;', $inputs];
    }

    /**
     * Compares offset evaluation with PHP: an input where PHP throws or warns must make the model unknown for the
     * matching reason, and the model must agree with PHP on the other inputs.
     */
    #[DataProvider('offsetSafetyCases')]
    public function testOffsetSafetyAgreesWithPhp(string $body): void
    {
        // Fixed test bodies, mirroring PhpExecutionComparisonTest: PHP executes the same function the model verifies.
        $function = eval("return static function (int \$x): int { {$body} };");
        $outputs = [];
        $failures = [];
        set_error_handler(static fn (int $severity, string $message): never => throw new \ErrorException($message, 0, $severity));
        try {
            foreach ([0, 1, 2, -1] as $input) {
                try {
                    $outputs[$input] = $function($input);
                } catch (\DivisionByZeroError) {
                    $failures[$input] = 'Cannot establish operation safety.';
                } catch (\ErrorException) {
                    $failures[$input] = 'Cannot establish variable initialization.';
                }
            }
        } finally {
            restore_error_handler();
        }

        if ($outputs !== []) {
            $ensures = implode(' || ', array_map(static fn (int $input, int $output): string => "(\$x === {$input} && \$result === {$output})", array_keys($outputs), $outputs));
            self::assertSame(VerificationStatus::Verified, $this->verify(self::fnTyped('int $x', 'int', $body, $ensures, self::domain(array_keys($outputs))))->status);
        }

        foreach ($failures as $input => $message) {
            $result = $this->verify(self::fnTyped('int $x', 'int', $body, 'true', self::domain([$input])));
            self::assertSame(VerificationStatus::Unknown, $result->status, "{$input}: {$result->message}");
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function offsetSafetyCases(): iterable
    {
        yield 'isset of an absent variable' => ['if (isset($y[intdiv(1, $x)])) { return 1; } return 0;'];
        yield 'empty of an absent variable' => ['if (empty($y[intdiv(1, $x)])) { return 1; } return 0;'];
        yield 'coalescing an absent variable' => ['return $y[intdiv(1, $x)] ?? 7;'];
        yield 'nested offsets of an absent variable' => ['if (isset($y[$x][intdiv(1, $x)])) { return 1; } return 0;'];
        yield 'inner offset of an absent variable' => ['if (isset($y[intdiv(1, $x)][0])) { return 1; } return 0;'];
        yield 'inner offset of an existing array' => ['$a = [1 => [5]]; if (isset($a[intdiv(1, $x)][0])) { return 1; } return 0;'];
        yield 'unsafe left operand of coalescing' => ['return intdiv(10, $x) ?? 3;'];
        yield 'isset of an existing array' => ['$a = [1 => 5]; if (isset($a[intdiv(1, $x)])) { return 1; } return 0;'];
        yield 'coalescing an existing array' => ['$a = [1 => 5]; return $a[intdiv(1, $x)] ?? 3;'];
        yield 'isset after an unset argument' => ['if (isset($y, $z[intdiv(1, $x)])) { return 1; } return 0;'];
        yield 'isset after a set argument' => ['$y = 1; if (isset($y, $z[intdiv(1, $x)])) { return 1; } return 0;'];
        yield 'unset of an absent variable' => ['unset($y[intdiv(1, $x)]); return 1;'];
        yield 'unset of null' => ['$y = null; unset($y[intdiv(1, $x)]); return 1;'];
        yield 'unset of an existing array' => ['$a = [1 => 5]; unset($a[intdiv(1, $x)]); return count($a);'];
    }

    /**
     * @param list<int|null> $inputs Arguments to try.
     */
    private static function domain(array $inputs): string
    {
        return implode(' || ', array_map(static fn (?int $input): string => '$x === ' . var_export($input, true), $inputs));
    }

    private static function fn(string $parameterType, string $body, string $ensures): string
    {
        return self::fnTyped("{$parameterType} \$x", self::returnType($body), $body, $ensures);
    }

    private static function returnType(string $body): string
    {
        return preg_match('/return (isset|empty)\(/', $body) === 1 ? 'bool' : 'int';
    }

    private static function fnTyped(string $parameters, string $return, string $body, string $ensures, ?string $requires = null): string
    {
        $precondition = $requires === null ? '' : "#[\\PHPVerify\\Requires('{$requires}')]\n";

        return "<?php\n{$precondition}#[\\PHPVerify\\Ensures('{$ensures}')]\nfunction subject({$parameters}): {$return} {\n{$body}\n}\n";
    }

    private function verify(string $source): VerificationResult
    {
        $results = (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))->verify($source);
        self::assertCount(1, $results);

        return $results[0];
    }
}
