<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SourceVerifierTest extends TestCase
{
    #[DataProvider('cases')]
    public function testVerification(string $source, VerificationStatus $expected): void
    {
        $results = (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))->verify('<?php ' . $source);

        self::assertCount(1, $results);
        self::assertSame($expected, $results[0]->status, $results[0]->message);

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

        yield 'unsupported assignment' => [
            <<<'PHP'
            #[\PHPVerify\Ensures('$result === $x')]
            function assigned(int $x): int { $x = 0; return $x; }
            PHP,
            VerificationStatus::Unknown,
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
