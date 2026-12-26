<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationStatus;

final class SourceVerifierTest extends TestCase
{
    #[DataProvider('cases')]
    public function testVerification(string $source, VerificationStatus $expected, ?string $message = null): void
    {
        $results = (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))->verify('<?php ' . $source);

        self::assertCount(1, $results);
        self::assertSame($expected, $results[0]->status, $results[0]->message);

        if ($message !== null) {
            self::assertStringContainsString($message, $results[0]->message);
        }

        if ($expected === VerificationStatus::Disproved) {
            self::assertNotNull($results[0]->counterexample);
        }
    }

    public static function cases(): iterable
    {
        yield 'valid reservation' => [
            <<<'PHP'
            use PHPVerify\Requires;
            use PHPVerify\Ensures;
            #[Requires('$stock >= 0 && $quantity > 0')]
            #[Ensures('$result >= 0 && $result <= $stock')]
            #[Ensures('($quantity <= $stock && $result === $stock - $quantity) || ($quantity > $stock && $result === $stock)')]
            function reserve(int $stock, int $quantity): int {
                if ($quantity <= $stock) { return $stock - $quantity; }
                return $stock;
            }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'incorrect subtraction' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$stock >= 0 && $quantity > 0')]
            #[\PHPVerify\Ensures('$result >= 0')]
            function reserve(int $stock, int $quantity): int {
                return $stock - $quantity;
            }
            PHP,
            VerificationStatus::Disproved,
        ];

        yield 'overflow cannot verify' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === $x + 1')]
            function increment(int $x): int { return $x + 1; }
            PHP,
            VerificationStatus::Unknown,
        ];

        yield 'short circuit avoids overflow' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x >= 0')]
            #[\PHPVerify\Ensures('$result === true')]
            function checked(int $x): bool {
                return $x >= 9223372036854775807 || $x + 1 > $x;
            }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'vacuous precondition' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x > 0 && $x < 0')]
            #[\PHPVerify\Ensures('false')]
            function impossible(int $x): int { return $x; }
            PHP,
            VerificationStatus::Unknown,
        ];

        yield 'fallthrough' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === $x')]
            function incomplete(int $x): int { if ($x > 0) { return $x; } }
            PHP,
            VerificationStatus::Unknown,
        ];

        yield 'elseif and final else' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result >= 0 && $result <= 1')]
            function bucket(int $x): int {
                if ($x < 0) { return 0; }
                elseif ($x === 0) { return 0; }
                else { return 1; }
            }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'reassigned parameter is not the original parameter' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === $x')]
            function assigned(int $x): int { $x = 0; return $x; }
            PHP,
            VerificationStatus::Disproved,
        ];

        yield 'local variable assignment' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$a >= 0 && $a <= 1000 && $b >= 0 && $b <= 1000')]
            #[\PHPVerify\Ensures('$result === $a + $b')]
            function total(int $a, int $b): int {
                $sum = $a + $b;
                return $sum;
            }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'sequential reassignment' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x >= -1000 && $x <= 1000')]
            #[\PHPVerify\Ensures('$result === $x')]
            function roundTrip(int $x): int {
                $y = $x;
                $y = $y * 2;
                $y = $y - $x;
                return $y;
            }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'incorrect reassignment' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x >= -1000 && $x <= 1000')]
            #[\PHPVerify\Ensures('$result === $x')]
            function roundTrip(int $x): int {
                $y = $x * 2;
                $y = $y + $x;
                return $y;
            }
            PHP,
            VerificationStatus::Disproved,
        ];

        yield 'postcondition uses original parameter value' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x < 9223372036854775807')]
            #[\PHPVerify\Ensures('$result === $x + 1')]
            function next(int $x): int {
                $x = $x + 1;
                return $x;
            }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'local named result does not alias the return value' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === $x')]
            function identity(int $x): int {
                $result = 0;
                return $x;
            }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'boolean local variable' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === ($admin && $allowed)')]
            function permits(bool $admin, bool $allowed): bool {
                $granted = $admin && $allowed;
                return $granted;
            }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'independent branch states' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result >= 0 && $result <= 100')]
            #[\PHPVerify\Ensures('($x < 0 && $result === 0) || ($x > 100 && $result === 100) || ($x >= 0 && $x <= 100 && $result === $x)')]
            function clamp(int $x): int {
                $y = $x;
                if ($x < 0) { $y = 0; }
                elseif ($x > 100) { $y = 100; }
                return $y;
            }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'branch assignment does not leak into sibling branch' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('($flag && $result === 1) || (!$flag && $result === 0)')]
            function select(bool $flag): int {
                $y = 0;
                if ($flag) { $y = 1; } else { $z = 2; }
                return $y;
            }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'branch assignment missing on one path' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function select(bool $flag): int {
                $y = 0;
                if ($flag) { $y = 1; }
                return $y;
            }
            PHP,
            VerificationStatus::Disproved,
        ];

        yield 'condition reads reassigned value' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x >= 0 && $x <= 10')]
            #[\PHPVerify\Ensures('$result === true')]
            function grows(int $x): bool {
                $y = $x + 5;
                if ($y > $x) { return true; }
                return false;
            }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'assignment at upper overflow boundary' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x <= 9223372036854775806')]
            #[\PHPVerify\Ensures('$result === 0')]
            function boundary(int $x): int { $y = $x + 1; return 0; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'unused assignment overflow cannot verify' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x <= 9223372036854775807')]
            #[\PHPVerify\Ensures('$result === 0')]
            function overflow(int $x): int { $y = $x + 1; return 0; }
            PHP,
            VerificationStatus::Unknown,
            'Cannot establish operation safety.',
        ];

        yield 'assignment at lower overflow boundary' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x >= -9223372036854775807')]
            #[\PHPVerify\Ensures('$result === $x - 1')]
            function previous(int $x): int { $y = $x - 1; return $y; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'assignment below lower overflow boundary' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === $x - 1')]
            function previous(int $x): int { $y = $x - 1; return $y; }
            PHP,
            VerificationStatus::Unknown,
            'Cannot establish operation safety.',
        ];

        yield 'branch guards assignment overflow' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result >= $x')]
            function saturating(int $x): int {
                if ($x < 9223372036854775807) { $y = $x + 1; return $y; }
                return $x;
            }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'reachable uninitialized variable' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function maybe(int $x): int {
                if ($x > 0) { $y = 1; }
                return $y;
            }
            PHP,
            VerificationStatus::Unknown,
            'Cannot establish variable initialization.',
        ];

        yield 'unreachable uninitialized read' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result >= 0')]
            function guarded(int $x): int {
                if ($x > 0) { $y = 1; }
                if ($x > 0) { return $y; }
                return 0;
            }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'uninitialized variable in condition' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function check(int $x): int {
                if ($x > 0) { return 1; }
                elseif ($y > 0) { return 1; }
                return 1;
            }
            PHP,
            VerificationStatus::Unknown,
            'Cannot establish variable initialization.',
        ];

        yield 'never assigned variable' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 0')]
            function undefined(int $x): int { return $missing; }
            PHP,
            VerificationStatus::Unknown,
            'Cannot establish variable initialization.',
        ];

        yield 'self-referential initialization' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function increment(int $x): int { $y = $y + 1; return 1; }
            PHP,
            VerificationStatus::Unknown,
            'Cannot establish variable initialization.',
        ];

        yield 'reassignment changing return type' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 0')]
            function retyped(int $x): int { $x = true; return $x; }
            PHP,
            VerificationStatus::Unknown,
            'Expected Int, got Bool.',
        ];

        yield 'contract referencing local variable' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === $y')]
            function local(int $x): int { $y = $x; return $y; }
            PHP,
            VerificationStatus::Unknown,
            'Undefined variable: $y.',
        ];

        yield 'unsupported reference assignment' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function alias(int $x): int { $y = &$x; return 1; }
            PHP,
            VerificationStatus::Unknown,
            'Expr_AssignRef',
        ];

        yield 'element assignment creates an array' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === $x')]
            function element(int $x): int { $items[0] = $x; return $items[0]; }
            PHP,
            VerificationStatus::Verified,
            'All postconditions hold',
        ];

        yield 'unsupported list assignment' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function destructure(int $x): int { [$a] = $x; return 1; }
            PHP,
            VerificationStatus::Unknown,
            'Only assignments to local variables and their elements are supported.',
        ];

        yield 'unsupported superglobal assignment' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function superglobal(int $x): int { $_GET = $x; return 1; }
            PHP,
            VerificationStatus::Unknown,
            'Only assignments to local variables and their elements are supported.',
        ];

        yield 'postfix increment yields the previous value' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x > -1000 && $x < 1000')]
            #[\PHPVerify\Ensures('$result === 10 * $x + $x + 1')]
            function postfix(int $x): int { $y = $x++; return 10 * $y + $x; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'prefix increment yields the new value' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x > -1000 && $x < 1000')]
            #[\PHPVerify\Ensures('$result === 11 * ($x + 1)')]
            function prefix(int $x): int { $y = ++$x; return 10 * $y + $x; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'postfix and prefix values are not interchangeable' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x < 1000')]
            #[\PHPVerify\Ensures('$result === $x + 1')]
            function postfix(int $x): int { return $x++; }
            PHP,
            VerificationStatus::Disproved,
        ];

        yield 'decrement statements' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x > -1000')]
            #[\PHPVerify\Ensures('$result === $x - 2')]
            function decrement(int $x): int { $x--; --$x; return $x; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'increment at the integer maximum' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x <= 9223372036854775807')]
            #[\PHPVerify\Ensures('true')]
            function increment(int $x): int { $x++; return 0; }
            PHP,
            VerificationStatus::Unknown,
            'Cannot establish operation safety.',
        ];

        yield 'increment just below the integer maximum' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x < 9223372036854775807')]
            #[\PHPVerify\Ensures('$result === $x + 1')]
            function increment(int $x): int { $x++; return $x; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'decrement at the integer minimum' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function decrement(int $x): int { --$x; return 0; }
            PHP,
            VerificationStatus::Unknown,
            'Cannot establish operation safety.',
        ];

        yield 'postfix increment overflow is checked although its value is the old one' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === $x')]
            function postfix(int $x): int { return $x++; }
            PHP,
            VerificationStatus::Unknown,
            'Cannot establish operation safety.',
        ];

        yield 'compound assignments' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x >= 0 && $x < 1000 && $y >= 0 && $y < 1000')]
            #[\PHPVerify\Ensures('$result === 3 * ($x + $y) - $y')]
            function compound(int $x, int $y): int { $total = $x; $total += $y; $total *= 3; $total -= $y; return $total; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'compound assignment reading its own target' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x >= 0 && $x < 1000')]
            #[\PHPVerify\Ensures('$result === 4 * $x')]
            function doubled(int $x): int { $x += $x; $x *= 2; return $x; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'compound assignment overflow' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x > 0')]
            #[\PHPVerify\Ensures('true')]
            function grow(int $x): int { $x *= 2; return 0; }
            PHP,
            VerificationStatus::Unknown,
            'Cannot establish operation safety.',
        ];

        yield 'incorrect compound assignment' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x >= 0 && $x < 1000')]
            #[\PHPVerify\Ensures('$result === $x + 1')]
            function shrink(int $x): int { $x -= 1; return $x; }
            PHP,
            VerificationStatus::Disproved,
        ];

        yield 'compound assignment in a nested expression' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x >= 0 && $x < 1000')]
            #[\PHPVerify\Ensures('$result === 2 * $x + 1 + 2 * $x')]
            function nested(int $x): int { $y = ($x *= 2) + 1; return $y + $x; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'updates of different variables in one expression' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x >= 0 && $x < 1000 && $y >= 0 && $y < 1000')]
            #[\PHPVerify\Ensures('$result === 2 * ($x + 1) - $y + 10 * ($x + 1) + 100 * ($y - 1)')]
            function nested(int $x, int $y): int { $z = 2 * ++$x - $y--; return $z + 10 * $x + 100 * $y; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'chained assignment' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x >= 0 && $x < 1000')]
            #[\PHPVerify\Ensures('$result === 2 * $x')]
            function chained(int $x): int { $a = $b = $x; return $a + $b; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'assignment inside condition' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === $x || $result === 0')]
            function inline(int $x): int { if (($y = $x) > 0) { return $y; } return 0; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'increment inside condition applies to every branch' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x >= 0 && $x < 1000')]
            #[\PHPVerify\Ensures('$result === $x + 1 || $result === -($x + 1)')]
            #[\PHPVerify\Ensures('($x >= 1 && $result > 0) || ($x < 1 && $result < 0)')]
            function branch(int $x): int { if (++$x > 1) { return $x; } return 0 - $x; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'updates stay isolated to their branch' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x > -1000 && $x < 1000')]
            #[\PHPVerify\Ensures('($flag && $result === $x + 1) || (!$flag && $result === $x - 1)')]
            function branch(int $x, bool $flag): int { if ($flag) { $x++; } else { $x--; } return $x; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'increment after reassignment' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 6')]
            function reassigned(int $x): int { $x = 5; $x++; return $x; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'unsupported order-dependent read after update' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x < 1000')]
            #[\PHPVerify\Ensures('$result === 2 * $x + 1')]
            function ordered(int $x): int { return $x + $x++; }
            PHP,
            VerificationStatus::Unknown,
            'Unsupported evaluation order: $x is updated',
        ];

        yield 'unsupported order-dependent read in a nested operand' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x < 1000')]
            #[\PHPVerify\Ensures('$result === 2 * $x')]
            function ordered(int $x): int { return ($x + 0) + $x++; }
            PHP,
            VerificationStatus::Unknown,
            'Unsupported evaluation order: $x is updated',
        ];

        yield 'unsupported repeated update of one variable' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x < 1000')]
            #[\PHPVerify\Ensures('$result === $x')]
            function ordered(int $x): int { $x = $x++; return $x; }
            PHP,
            VerificationStatus::Unknown,
            'Unsupported evaluation order: $x is updated',
        ];

        yield 'update in short-circuit operand' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x < 1000')]
            #[\PHPVerify\Ensures('$result === ($flag && $x > 0 ? 1 : 0)')]
            function guarded(int $x, bool $flag): int { if ($flag && ++$x > 1) { return 1; } return 0; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'unsupported null-coalescing assignment' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function coalesce(int $x): int { $x ??= 1; return 1; }
            PHP,
            VerificationStatus::Unknown,
            'Expr_AssignOp_Coalesce',
        ];

        yield 'unsupported compound exponentiation' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function power(int $x): int { $x **= 2; return 1; }
            PHP,
            VerificationStatus::Unknown,
            'Expr_BinaryOp_Pow',
        ];

        yield 'increment of an undefined variable' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function undefined(int $x): int { $y++; return 1; }
            PHP,
            VerificationStatus::Unknown,
            'Cannot establish variable initialization.',
        ];

        yield 'unsupported Boolean increment' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === $flag')]
            function toggle(bool $flag): bool { $flag++; return $flag; }
            PHP,
            VerificationStatus::Unknown,
            'Expected Int, got Bool.',
        ];

        yield 'unsupported increment of a superglobal' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function superglobal(int $x): int { $_GET++; return 1; }
            PHP,
            VerificationStatus::Unknown,
            'Only assignments to local variables and their elements are supported.',
        ];

        yield 'exact division' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x > -1000 && $x < 1000')]
            #[\PHPVerify\Ensures('$result === $x')]
            function halve(int $x): int { return (2 * $x) / 2; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'inexact division is a float' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function halve(int $x): int { return $x / 2; }
            PHP,
            VerificationStatus::Unknown,
            'Cannot establish operation safety.',
        ];

        yield 'division by zero' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x === 0')]
            #[\PHPVerify\Ensures('true')]
            function divide(int $x, int $y): int { return $y / $x; }
            PHP,
            VerificationStatus::Unknown,
            'Cannot establish operation safety.',
        ];

        yield 'division of the integer minimum by minus one' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x === -9223372036854775807 - 1')]
            #[\PHPVerify\Ensures('true')]
            function divide(int $x): int { return $x / -1; }
            PHP,
            VerificationStatus::Unknown,
            'Cannot establish operation safety.',
        ];

        yield 'division of the integer minimum by one' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x === -9223372036854775807 - 1')]
            #[\PHPVerify\Ensures('$result === $x')]
            function divide(int $x): int { return $x / 1; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'division guarded by divisibility' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x >= 0 && $x < 1000')]
            #[\PHPVerify\Ensures('$result >= 0 && 2 * $result <= $x')]
            function half(int $x): int { if ($x % 2 === 0) { return $x / 2; } return ($x - 1) / 2; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'modulo keeps the sign of the dividend' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$d !== 0')]
            #[\PHPVerify\Ensures('($x >= 0 && $result >= 0) || ($x < 0 && $result <= 0)')]
            function remainder(int $x, int $d): int { return $x % $d; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'modulo is not Euclidean' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$d !== 0')]
            #[\PHPVerify\Ensures('$result >= 0')]
            function remainder(int $x, int $d): int { return $x % $d; }
            PHP,
            VerificationStatus::Disproved,
        ];

        yield 'modulo by zero' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function remainder(int $x, int $d): int { return $x % $d; }
            PHP,
            VerificationStatus::Unknown,
            'Cannot establish operation safety.',
        ];

        yield 'compound division and modulo' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$x >= 0 && $x < 1000')]
            #[\PHPVerify\Ensures('$result === 2 * $x % 7')]
            function compound(int $x): int { $y = 4 * $x; $y /= 2; $y %= 7; return $y; }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'intdiv truncates toward zero' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$d !== 0 && $x !== -9223372036854775807 - 1')]
            #[\PHPVerify\Ensures('$result === \intdiv($x, $d) && $x - $result * $d === $x % $d')]
            function quotient(int $x, int $d): int { return intdiv($x, $d); }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'intdiv of the integer minimum by minus one' => [
            <<<'PHP'
            #[\PHPVerify\Requires('$d !== 0')]
            #[\PHPVerify\Ensures('true')]
            function quotient(int $x, int $d): int { return \intdiv($x, $d); }
            PHP,
            VerificationStatus::Unknown,
            'Cannot establish operation safety.',
        ];

        yield 'unsupported unqualified intdiv in a namespace' => [
            <<<'PHP'
            namespace App;
            #[\PHPVerify\Ensures('true')]
            function quotient(int $x): int { return intdiv($x, 2); }
            PHP,
            VerificationStatus::Unknown,
            'Unsupported call to intdiv()',
        ];

        yield 'unsupported imported intdiv' => [
            <<<'PHP'
            use function App\intdiv;
            #[\PHPVerify\Ensures('true')]
            function quotient(int $x): int { return intdiv($x, 2); }
            PHP,
            VerificationStatus::Unknown,
            'Unsupported call to App\intdiv()',
        ];

        yield 'unsupported intdiv with named arguments' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function quotient(int $x): int { return \intdiv(num2: 2, num1: $x); }
            PHP,
            VerificationStatus::Unknown,
            'Unsupported call to intdiv()',
        ];

        yield 'undefined division in a contract' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === $x / 2')]
            function identity(int $x): int { return $x; }
            PHP,
            VerificationStatus::Unknown,
            'Cannot establish contract well-definedness.',
        ];

        yield 'unsupported increment in a contract' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === $x++')]
            function identity(int $x): int { return $x; }
            PHP,
            VerificationStatus::Unknown,
            'Expr_PostInc',
        ];

        yield 'unsupported unknown function in assignment' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result >= 0')]
            function absolute(int $x): int { $y = magnitude($x); return $y; }
            PHP,
            VerificationStatus::Unknown,
            'Unsupported call to magnitude()',
        ];

        yield 'loop without a termination measure' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 0')]
            function loop(int $x): int { $y = 0; while ($y < 0) { $y = $y + 1; } return $y; }
            PHP,
            VerificationStatus::Unknown,
            'Cannot establish termination.',
        ];

        yield 'exploration limit with assignments' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result >= 0')]
            function paths(int $x): int {
                $y = 0;
                if ($x > 1) { $y = 1; } if ($x > 2) { $y = 2; } if ($x > 3) { $y = 3; }
                if ($x > 4) { $y = 4; } if ($x > 5) { $y = 5; } if ($x > 6) { $y = 6; }
                if ($x > 7) { $y = 7; } if ($x > 8) { $y = 8; } if ($x > 9) { $y = 9; }
                if ($x > 10) { $y = 10; } if ($x > 11) { $y = 11; } if ($x > 12) { $y = 12; }
                return $y;
            }
            PHP,
            VerificationStatus::Unknown,
            'Control-flow exploration limit exceeded.',
        ];

        yield 'symbolic expression size limit' => [
            '#[\PHPVerify\Requires(\'$x === 0\')] #[\PHPVerify\Ensures(\'$result === 0\')] function grow(int $x): int { '
                . str_repeat('$x = $x + $x; ', 20) . 'return $x; }',
            VerificationStatus::Unknown,
            'Symbolic expression size limit exceeded.',
        ];

        yield 'expression size limit counts safety conditions' => [
            '#[\PHPVerify\Ensures(\'$result === $result\')] function chain(int $x): int { return $x' . str_repeat(' + $x', 800) . '; }',
            VerificationStatus::Unknown,
            'Symbolic expression size limit exceeded.',
        ];

        yield 'abs of an unbounded value' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result >= 0')]
            function absolute(int $x): int { return abs($x); }
            PHP,
            VerificationStatus::Unknown,
            'Cannot establish operation safety.',
        ];

        yield 'static method and aliases' => [
            <<<'PHP'
            namespace Example;
            use PHPVerify\Ensures as Post;
            class Policy {
                #[Post('$result === ($admin && $allowed)')]
                public static function permits(bool $admin, bool $allowed): bool {
                    if ($admin) { return $allowed; }
                    return false;
                }
            }
            PHP,
            VerificationStatus::Verified,
        ];

        yield 'unsupported contract injection' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('true; return false')]
            function invalid(bool $x): bool { return $x; }
            PHP,
            VerificationStatus::Unknown,
        ];

        yield 'unsatisfiable zero-argument precondition' => [
            <<<'PHP'
            #[\PHPVerify\Requires('false')]
            #[\PHPVerify\Ensures('true')]
            function unreachable(): bool { return true; }
            PHP,
            VerificationStatus::Unknown,
        ];
    }

    public function testUnannotatedFunctionIsNotVerified(): void
    {
        self::assertSame([], (new SourceVerifier(new Z3Solver()))->verify('<?php function plain(int $value): int { return $value; }'));
    }

    public function testUnavailableSolverFailsClosed(): void
    {
        $results = (new SourceVerifier(new Z3Solver('/nonexistent/z3')))->verify(
            '<?php #[\PHPVerify\Ensures(\'$result === $x\')] function identity(int $x): int { return $x; }',
        );

        self::assertSame(VerificationStatus::Unknown, $results[0]->status);
    }

    public function testAModelCutOffByTheTimeoutIsNotUsed(): void
    {
        $binary = (string) tempnam(sys_get_temp_dir(), 'z3');
        file_put_contents($binary, "#!/bin/sh\nif grep -q get-value; then printf 'sat\\n((v_x 1)\\n (v_y ((as const (Array Int Int)) 3))timeout\\n'; else echo sat; fi\n");
        chmod($binary, 0o700);
        try {
            $result = (new Z3Solver($binary))->check(['v_x' => 'Int', 'v_y' => '(Array Int Int)'], 'true');
        } finally {
            unlink($binary);
        }

        self::assertSame(SolverStatus::Satisfiable, $result->status);
        self::assertNull($result->model);
    }
}
