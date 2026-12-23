<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationStatus;

/**
 * Compares the symbolic model with the result of running the same function body in PHP.
 */
final class PhpExecutionComparisonTest extends TestCase
{
    private const int MIN = PHP_INT_MIN;
    private const int MAX = PHP_INT_MAX;

    /**
     * A modelled body must be verified for PHP's own int result and disproved for any other value;
     * a body PHP does not complete with that int must never be verified.
     */
    #[DataProvider('cases')]
    public function testModelAgreesWithPhp(string $body, int $a, int $b, string $phpOutcome, VerificationStatus $expected): void
    {
        $outcome = $this->execute($body, $a, $b);
        $precondition = '$a === ' . self::literal($a) . ' && $b === ' . self::literal($b);

        self::assertSame($phpOutcome, $outcome instanceof \Throwable ? $outcome::class : get_debug_type($outcome));

        if ($expected === VerificationStatus::Verified) {
            self::assertIsInt($outcome);
            self::assertSame(VerificationStatus::Verified, $this->verify($body, $precondition, '$result === ' . self::literal($outcome)));
            self::assertSame(VerificationStatus::Disproved, $this->verify($body, $precondition, '$result !== ' . self::literal($outcome)));

            return;
        }

        $postcondition = is_int($outcome) ? '$result === ' . self::literal($outcome) : 'true';
        self::assertSame($expected, $this->verify($body, $precondition, $postcondition));
    }

    public static function cases(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;

        yield 'exact division' => ['return $a / $b;', 6, 3, 'int', $verified];
        yield 'exact negative division' => ['return $a / $b;', -6, 3, 'int', $verified];
        yield 'zero dividend' => ['return $a / $b;', 0, 5, 'int', $verified];
        yield 'integer minimum divided by one' => ['return $a / $b;', self::MIN, 1, 'int', $verified];
        yield 'inexact division' => ['return $a / $b;', 7, 2, 'float', $unknown];
        yield 'inexact negative division' => ['return $a / $b;', -7, 2, 'float', $unknown];
        yield 'division by zero' => ['return $a / $b;', 1, 0, \DivisionByZeroError::class, $unknown];
        yield 'integer minimum divided by minus one' => ['return $a / $b;', self::MIN, -1, 'float', $unknown];

        yield 'positive modulo' => ['return $a % $b;', 7, 3, 'int', $verified];
        yield 'negative dividend modulo' => ['return $a % $b;', -7, 3, 'int', $verified];
        yield 'negative divisor modulo' => ['return $a % $b;', 7, -3, 'int', $verified];
        yield 'negative operands modulo' => ['return $a % $b;', -7, -3, 'int', $verified];
        yield 'integer minimum modulo minus one' => ['return $a % $b;', self::MIN, -1, 'int', $verified];
        yield 'integer maximum modulo two' => ['return $a % $b;', self::MAX, 2, 'int', $verified];
        yield 'integer minimum modulo integer maximum' => ['return $a % $b;', self::MIN, self::MAX, 'int', $verified];
        yield 'modulo by zero' => ['return $a % $b;', 7, 0, \DivisionByZeroError::class, $unknown];

        yield 'intdiv of a negative dividend' => ['return intdiv($a, $b);', -7, 2, 'int', $verified];
        yield 'intdiv by a negative divisor' => ['return intdiv($a, $b);', 7, -2, 'int', $verified];
        yield 'intdiv of the integer maximum by minus one' => ['return intdiv($a, $b);', self::MAX, -1, 'int', $verified];
        yield 'intdiv by zero' => ['return intdiv($a, $b);', 1, 0, \DivisionByZeroError::class, $unknown];
        yield 'intdiv of the integer minimum by minus one' => ['return intdiv($a, $b);', self::MIN, -1, \ArithmeticError::class, $unknown];

        yield 'abs of a negative value' => ['return abs($a);', -7, 0, 'int', $verified];
        yield 'abs of the integer maximum' => ['return abs($a);', self::MAX, 0, 'int', $verified];
        yield 'abs of the integer minimum plus one' => ['return abs($a);', self::MIN + 1, 0, 'int', $verified];
        yield 'abs of the integer minimum' => ['return abs($a);', self::MIN, 0, 'float', $unknown];
        yield 'min of two values' => ['return min($a, $b);', 3, -4, 'int', $verified];
        yield 'max of two values' => ['return max($a, $b);', 3, -4, 'int', $verified];
        yield 'max of equal values' => ['return max($a, $b);', 5, 5, 'int', $verified];
        yield 'min of the integer extremes' => ['return min($a, $b);', self::MAX, self::MIN, 'int', $verified];
        yield 'max of three values' => ['return max($a, $b, 0);', -3, -4, 'int', $verified];
        yield 'min of four values' => ['return min($b, $a, 2, $a - 1);', 3, 9, 'int', $verified];
        yield 'max of repeated values' => ['return max($a, $b, $a, $b, $a);', -2, 7, 'int', $verified];
        yield 'min of repeated values' => ['return min($b, $a, $b, $a, $b);', -2, 7, 'int', $verified];
        yield 'nested min and max' => ['return min(max($a, $b), $a - 1, max($b, 0));', 4, -6, 'int', $verified];
        yield 'max of the integer extremes and zero' => ['return max($b, 0, $a);', self::MIN, self::MAX, 'int', $verified];
        yield 'min of the integer extremes and zero' => ['return min($a, 0, $b);', self::MAX, self::MIN, 'int', $verified];

        yield 'increment below the maximum' => ['$a++; return $a;', self::MAX - 1, 0, 'int', $verified];
        yield 'increment at the maximum' => ['$a++; return $a;', self::MAX, 0, 'float', $unknown];
        yield 'decrement at the minimum' => ['$a--; return $a;', self::MIN, 0, 'float', $unknown];
        yield 'decrement of zero' => ['--$a; return $a;', 0, 0, 'int', $verified];
        yield 'postfix return value' => ['return $a++;', 3, 0, 'int', $verified];
        yield 'prefix return value' => ['return ++$a;', 3, 0, 'int', $verified];
        yield 'postfix return value at the maximum' => ['return $a++;', self::MAX, 0, 'int', $unknown];
        yield 'postfix value and new variable value' => ['$y = $a++; return 10 * $y + $a;', 3, 0, 'int', $verified];
        yield 'prefix value and new variable value' => ['$y = ++$a; return 10 * $y + $a;', 3, 0, 'int', $verified];
        yield 'postfix decrement in a nested expression' => ['return ($a *= 2) + $b--;', 3, 4, 'int', $verified];

        yield 'compound assignments' => ['$a += $b; $a *= 2; $a -= 1; return $a;', 3, 4, 'int', $verified];
        yield 'compound assignment overflow' => ['$a += $b; return $a;', self::MAX, 1, 'float', $unknown];
        yield 'exact compound division' => ['$a /= $b; return $a;', 8, 2, 'int', $verified];
        yield 'inexact compound division' => ['$a /= $b; return $a;', 7, 2, 'float', $unknown];
        yield 'compound modulo' => ['$a %= $b; return $a;', -7, 3, 'int', $verified];
        yield 'chained assignment' => ['$x = $y = $a; return $x + $y;', 4, 0, 'int', $verified];

        yield 'increment in a taken condition' => ['if (++$a > 1) { return $a; } return -$a;', 1, 0, 'int', $verified];
        yield 'increment in a failed condition' => ['if (++$a > 1) { return $a; } return -$a;', 0, 0, 'int', $verified];
        yield 'increment in the then branch' => ['if ($b > 0) { $a++; } else { $a--; } return $a;', 5, 1, 'int', $verified];
        yield 'decrement in the else branch' => ['if ($b > 0) { $a++; } else { $a--; } return $a;', 5, 0, 'int', $verified];

        yield 'read before update fetches late' => ['return $a + $a++;', 1, 0, 'int', $unknown];
        yield 'nested read before update fetches early' => ['return ($a + 0) + $a++;', 1, 0, 'int', $unknown];
        yield 'assignment of own postfix increment' => ['$a = $a++; return $a;', 1, 0, 'int', $unknown];
    }

    /**
     * Runs the body as a PHP closure.
     *
     * @param string $body Function body over $a and $b.
     * @param int $a First argument.
     * @param int $b Second argument.
     * @return mixed Returned value, or the thrown error.
     */
    private function execute(string $body, int $a, int $b): mixed
    {
        $function = eval('return static function (int $a, int $b) { ' . $body . ' };');

        try {
            return $function($a, $b);
        } catch (\Throwable $error) {
            return $error;
        }
    }

    /**
     * Verifies the body against one precondition and postcondition.
     *
     * @param string $body Function body over $a and $b.
     * @param string $precondition Requires expression.
     * @param string $postcondition Ensures expression.
     * @return VerificationStatus Verification status.
     */
    private function verify(string $body, string $precondition, string $postcondition): VerificationStatus
    {
        $source = "<?php #[\\PHPVerify\\Requires('{$precondition}')] #[\\PHPVerify\\Ensures('{$postcondition}')] "
            . "function subject(int \$a, int \$b): int { {$body} }";
        $results = (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))->verify($source);

        self::assertCount(1, $results);

        return $results[0]->status;
    }

    /**
     * Formats an integer as a contract literal; the minimum has no positive counterpart literal.
     *
     * @param int $value Integer value.
     * @return string Contract expression denoting the value.
     */
    private static function literal(int $value): string
    {
        return $value === PHP_INT_MIN ? '(-9223372036854775807 - 1)' : (string) $value;
    }
}
