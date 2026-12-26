<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\VerificationStatus;

require_once __DIR__ . '/PhpComparisonTestCase.php';

/**
 * Match expressions, compared with PHP.
 */
final class MatchExpressionTest extends PhpComparisonTestCase
{
    /**
     * @param list<mixed> $inputs
     */
    #[DataProvider('programs')]
    public function testMatchesPhp(string $body, string $type = 'int', array $inputs = [-2, -1, 0, 1, 2, 3], string $returns = 'int'): void
    {
        $this->assertMatchesPhp($body, $type, $inputs, $returns);
    }

    /**
     * @return iterable<string, array{string, 1?: string, 2?: list<mixed>, 3?: string}>
     */
    public static function programs(): iterable
    {
        yield 'literal arms' => ['return match ($x) { 0 => 10, 1 => 11, default => 12 };'];
        yield 'default written first applies last' => ['return match ($x) { default => 12, 0 => 10, 1 => 11 };'];
        yield 'several conditions in one arm' => ['return match ($x) { 0, 2 => 10, -1, 1, 3 => 11, default => 12 };'];
        yield 'first equal condition wins' => ['return match ($x) { 0 => 10, 0, 1 => 11, default => 12 };'];
        yield 'comparison is strict for strings' => ['return match ($x) { "0" => 1, "" => 2, default => 3 };', 'string', ['', '0', '00', '0.0', 'a']];
        yield 'comparison is strict for null' => ['return match ($x) { 0 => 1, null => 2, default => 3 };', '?int', [null, 0, 1]];
        yield 'boolean subject' => ['return match ($x) { true => 1, false => 2 };', 'bool', [true, false]];
        yield 'match on true' => ['return match (true) { $x < 0 => 1, $x === 0 => 2, $x > 1 => 3, default => 4 };'];
        yield 'arms of different nullability' => ['return match ($x) { 0 => null, default => $x };', 'int', [-1, 0, 1], '?int'];
        yield 'subject evaluated once' => ['return match (step($o, 1, $x)) { 0 => 5, 1 => 6, 2 => 7, default => 8 };'];
        yield 'subject read before a condition changes the object' => ['return match ($o->value()) { step($o, 1, 1) => 5, 0 => 6, default => 7 } + $x;'];
        yield 'conditions evaluated in order until one matches' => ['return match ($x) { step($o, 1, 0) => 5, step($o, 2, 1), step($o, 3, 2) => 6, default => 7 };'];
        yield 'default evaluates every condition' => ['return match ($x) { step($o, 1, 0) => 5, default => step($o, 3, 9), step($o, 2, 1) => 6 };'];
        yield 'only the selected arm is evaluated' => ['return match ($x) { 0 => step($o, 1, 5), 1 => step($o, 2, 6), default => step($o, 3, 7) };'];
        yield 'assignments in arms' => ['match (true) { $x > 0 => $y = 1, default => $y = step($o, 1, 2) }; return $y;'];
        yield 'arm reading an assigned condition' => ['return match (true) { ($y = step($o, 1, $x)) > 0 => $y, default => $y - 1 };'];
        yield 'subject assigned and read in an arm' => ['return match ($y = step($o, 1, $x)) { 0 => 5, default => $y };'];
        yield 'precondition established by the arm' => ['return match (true) { $x > 0 => pred($x), default => 0 };'];
        yield 'undefined variable in the arm not selected' => ['if ($x > 0) { $y = 4; } return match (true) { $x > 0 => $y, default => 1 };'];
        yield 'throwing arm' => ['return match ($x) { 0 => throw new Low(), 1 => throw new High(), default => $x };'];
        yield 'throwing condition' => ['return match (2) { risky($x) => 5, default => 6 };'];
        yield 'throwing default' => ['return match ($x) { 0, 1 => $x, default => throw new Low() };'];
        yield 'nested match' => ['return match (true) { $x > 0 => match ($x) { 1 => step($o, 1, 5), default => 6 }, default => match ($x) { 0 => 7, default => step($o, 2, 8) } };'];
        yield 'operand evaluated after a match' => ['return match ($x) { 0 => step($o, 1, 1), default => 2 } + step($o, 2, $x);'];
        yield 'match in a condition' => ['if (match ($x) { 0 => step($o, 1, 1) > 0, default => false }) { return 1; } return 2;'];

        yield 'unhandled value' => ['return match ($x) { 0 => 5, 1 => 6 };'];
        yield 'unhandled value after every condition' => ['return match ($x) { step($o, 1, 0) => 5, step($o, 2, 1) => 6 };'];
        yield 'caught unhandled value' => ['try { return match ($x) { 0 => 5, 1 => 6 }; } catch (\UnhandledMatchError) { return step($o, 1, 7); }'];
        yield 'unhandled value is an Error' => ['try { return match ($x) { 0 => 5 }; } catch (\Exception) { return 6; } catch (\Error) { return 7; }'];
        yield 'match without arms' => ['return match (step($o, 1, $x)) {};'];
        yield 'match with only a default' => ['return match (step($o, 1, $x)) { default => 4 };'];
        yield 'exhaustive match without default' => ['return match ($x) { -2, -1 => 1, 0 => 2, 1, 2, 3 => 3 };'];
        yield 'exhaustive match on true' => ['return match (true) { $x < 0 => 1, $x === 0 => 2, $x > 0 => 3 };'];
        yield 'match in a loop' => ["\$i = 0; \$s = 0;\n/** @invariant \$i >= 0 && \$i <= 3 && (\$i > 0 || \$s === 0) && (\$i !== 1 || \$s === 1) && (\$i !== 2 || \$s === 3) && (\$i !== 3 || \$s === 8) && \$o->n === 0 @variant 3 - \$i */\nwhile (\$i < 3) { \$s += match (\$i) { 0 => 1, 1 => 2, 2 => 5 }; \$i++; } return \$s + \$x;"];
    }

    #[DataProvider('limits')]
    public function testStatus(VerificationStatus $expected, string $message, string $body, string $ensures = 'true', string $parameters = 'int $x'): void
    {
        $this->assertStatus($expected, $message, $body, $ensures, $parameters);
    }

    /**
     * @return iterable<string, array{VerificationStatus, string, string, 3?: string, 4?: string}>
     */
    public static function limits(): iterable
    {
        $unknown = VerificationStatus::Unknown;
        $verified = VerificationStatus::Verified;

        yield 'unhandled value not declared' => [$unknown, 'Cannot establish exception coverage.', 'return match ($x) { 0 => 5, 1 => 6 };'];
        yield 'exhaustive over every integer' => [$verified, '', 'return match (true) { $x < 0 => 1, $x >= 0 => 2 };', '$result === ($x < 0 ? 1 : 2)'];
        yield 'safety of an arm' => [$unknown, 'Cannot establish operation safety.', 'return match ($x) { 1 => 0, default => \intdiv(1, $x) };'];
        yield 'safety of an arm not selected' => [$verified, '', 'return match ($x) { 0 => 0, default => \intdiv(1, $x) };'];
        yield 'subject changed by a condition' => [$unknown, 'Unsupported evaluation order', 'return match ($x) { ($x = 1) => 1, 2 => 2, default => 3 };'];
        yield 'incomparable types' => [$unknown, 'Expected Int, got String', 'return match ($x) { "a" => 1, default => 2 };'];
        yield 'arms without a common type' => [$unknown, 'no common type', 'return match ($x) { 0 => 1, default => "a" };'];
        yield 'match in a contract' => [$verified, '', 'return $x > 0 ? 1 : 0;', '$result === match (true) { $x > 0 => 1, default => 0 }'];
        yield 'match in a contract without a default' => [$unknown, 'Expr_Throw', 'return 1;', 'match ($x) { 0 => true }'];
    }
}
