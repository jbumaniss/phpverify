<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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
            'Cannot establish integer safety.',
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
            'Cannot establish integer safety.',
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

        yield 'unsupported compound assignment' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function compound(int $x): int { $x += 1; return 1; }
            PHP,
            VerificationStatus::Unknown,
            'Expr_AssignOp_Plus',
        ];

        yield 'unsupported increment' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function increment(int $x): int { $x++; return 1; }
            PHP,
            VerificationStatus::Unknown,
            'Expr_PostInc',
        ];

        yield 'unsupported reference assignment' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function alias(int $x): int { $y = &$x; return 1; }
            PHP,
            VerificationStatus::Unknown,
            'Expr_AssignRef',
        ];

        yield 'unsupported array element assignment' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function element(int $x): int { $items[0] = $x; return 1; }
            PHP,
            VerificationStatus::Unknown,
            'Only assignments to local variables are supported.',
        ];

        yield 'unsupported list assignment' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function destructure(int $x): int { [$a] = $x; return 1; }
            PHP,
            VerificationStatus::Unknown,
            'Only assignments to local variables are supported.',
        ];

        yield 'unsupported superglobal assignment' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function superglobal(int $x): int { $_GET = $x; return 1; }
            PHP,
            VerificationStatus::Unknown,
            'Only assignments to local variables are supported.',
        ];

        yield 'unsupported chained assignment' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function chained(int $x): int { $a = $b = $x; return 1; }
            PHP,
            VerificationStatus::Unknown,
            'Expr_Assign',
        ];

        yield 'unsupported assignment inside condition' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function inline(int $x): int { if (($y = $x) > 0) { return 1; } return 1; }
            PHP,
            VerificationStatus::Unknown,
            'Expr_Assign',
        ];

        yield 'unsupported call in assignment' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result >= 0')]
            function absolute(int $x): int { $y = abs($x); return $y; }
            PHP,
            VerificationStatus::Unknown,
            'Expr_FuncCall',
        ];

        yield 'unsupported loop' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === 0')]
            function loop(int $x): int { $y = 0; while ($y < 0) { $y = $y + 1; } return $y; }
            PHP,
            VerificationStatus::Unknown,
            'Stmt_While',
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

        yield 'unsupported function call' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result >= 0')]
            function absolute(int $x): int { return abs($x); }
            PHP,
            VerificationStatus::Unknown,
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
}
