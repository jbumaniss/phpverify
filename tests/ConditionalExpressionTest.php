<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\VerificationStatus;

require_once __DIR__ . '/PhpComparisonTestCase.php';

/**
 * `&&`, `||`, `??`, ternaries and throw expressions whose operands have effects, compared with PHP.
 */
final class ConditionalExpressionTest extends PhpComparisonTestCase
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
        $nullable = ['?int', [null, -1, 0, 1, 2]];
        $bool = 'bool';
        $ints = [-2, -1, 0, 1, 2, 3];

        yield 'and evaluates the right operand only after a true left one' => ['return $x > 0 && step($o, 1, $x) > 1;', 'int', $ints, $bool];
        yield 'or evaluates the right operand only after a false left one' => ['return $x > 0 || step($o, 1, $x) === -1;', 'int', $ints, $bool];
        yield 'effects in both operands' => ['return step($o, 1, $x) > 0 && step($o, 2, $x) > 1;', 'int', $ints, $bool];
        yield 'nested short circuits' => ['return (step($o, 1, $x) > 1 || step($o, 2, $x) < 0) && step($o, 3, $x) !== 3;', 'int', $ints, $bool];
        yield 'integers are truthy unless zero' => ['return $x && step($o, 1, $x - 1);', 'int', $ints, $bool];
        yield 'strings are falsy when empty or zero' => ['return $x || step($o, 1, 0);', 'string', ['', '0', '00', 'a', '0.0', ' '], $bool];
        yield 'null is falsy' => ['return $x && step($o, 1, 1);', ...$nullable, ...[3 => $bool]];
        yield 'operand of an operator evaluated after it' => ['return ($x > 0 && step($o, 1, 1) === 1 ? 5 : 6) + step($o, 2, $x);'];
        yield 'operand of an operator evaluated before it' => ['return step($o, 2, $x) + ($x > 0 ? step($o, 1, 1) : 0);'];
        yield 'short circuit as a statement' => ['$x > 0 && step($o, 1, 1); $x < 0 || step($o, 2, 1); return $x;'];
        yield 'assignment in a skipped operand' => ['$y = 0; $x > 0 && ($y = $x + 1); return $y;'];
        yield 'assignment read by the next operand' => ['if (($y = step($o, 1, $x)) > 0 && $y < 3) { return $y; } return -1;'];
        yield 'assigned only where evaluated' => ['$x > 0 && ($y = $x); return $x > 0 ? $y : 9;'];
        yield 'skipped precondition' => ['return $x > 0 && pred($x) > 0 ? pred($x) : 0;'];

        yield 'call without a value as a statement' => ['$x > 0 && $o->add(1); $x < 0 || $o->add(2); $x === 0 ? $o->add(3) : $o->add(4); return 1;'];
        yield 'ternary with calls' => ['return $x > 0 ? step($o, 1, $x) : step($o, 2, -1);'];
        yield 'ternary condition with an effect' => ['return step($o, 1, $x) > 0 ? $x : step($o, 2, 7);'];
        yield 'nested ternaries' => ['return $x < 0 ? step($o, 1, 1) : ($x === 0 ? step($o, 2, 2) : ($x > 2 ? 3 : step($o, 3, 4)));'];
        yield 'ternary without effects' => ['return $x > 0 ? $x : -$x;'];
        yield 'ternary of an integer condition' => ['return $x ? 1 : 2;'];
        yield 'ternary of an array condition' => ['$a = $x > 1 ? [$x] : []; return $a ? 1 : 2;'];
        yield 'ternary mixing int and null' => ['return $x > 0 ? $x : null;', 'int', $ints, '?int'];
        yield 'undefined variable in the operand not evaluated' => ['if ($x > 0) { $y = 1; return $x > 0 ? $y : 2; } return $x > 0 ? $y : 3;'];
        yield 'ternary assigning in both branches' => ['$x > 0 ? $y = 1 : $y = step($o, 1, 2); return $y;'];
        yield 'shorthand ternary evaluates its value once' => ['return step($o, 1, $x) ?: step($o, 2, 9);'];
        yield 'shorthand ternary without effects' => ['return $x ?: 9;'];
        yield 'shorthand ternary removes null' => ['return $x ?: 9;', ...$nullable];
        yield 'shorthand ternary of a nullable call' => ['return maybe($x) ?: step($o, 1, 8);'];

        yield 'coalescing a parameter with a call' => ['return $x ?? step($o, 1, 5);', ...$nullable];
        yield 'coalescing a call evaluates it once' => ['return maybe(step($o, 1, $x)) ?? step($o, 2, 5);'];
        yield 'coalescing chain' => ['return maybe($x) ?? maybe($x + 1) ?? step($o, 1, 5);'];
        yield 'coalescing an element' => ['$a = [1 => 5]; return $a[$x] ?? step($o, 1, 6);'];
        yield 'coalescing an element with an offset evaluated once' => ['$a = [1 => 5]; return $a[step($o, 1, $x)] ?? step($o, 2, 6);'];
        yield 'coalescing nested elements evaluates every offset' => ['$a = [[5]]; return $a[step($o, 1, $x)][step($o, 2, 0)] ?? step($o, 3, 6);'];
        yield 'coalescing an unset variable' => ['unset($y); return $y ?? step($o, 1, 4);'];
        yield 'coalescing with an update in the offset' => ['$i = 0; $a = [5, 6]; $v = $a[$i++] ?? 9; return $v + $i;'];

        yield 'throw where a value is missing' => ['return $x ?? throw new Low();', ...$nullable];
        yield 'throw in a ternary' => ['return $x > 0 ? $x : throw new Low();'];
        yield 'throw in both branches' => ['return $x > 0 ? throw new High() : throw new Low();'];
        yield 'throw of a conditional exception' => ['throw $x > 0 ? new High() : new Low();'];
        yield 'throw after a short circuit' => ['$x > 0 || throw new Low(); return $x;'];
        yield 'throw in the condition' => ['return (step($o, 1, $x) ?: throw new Low()) > 0 ? 1 : 2;'];
        yield 'throw keeps earlier effects' => ['return step($o, 1, $x) + ($x > 0 ? 1 : throw new Low());'];
        yield 'throw skips later operands' => ['return ($x > 0 ? 1 : throw new Low()) + step($o, 1, $x);'];
        yield 'throw in an argument' => ['return step($o, 1, $x > 0 ? $x : throw new Low());'];
        yield 'caught throw expression' => ['try { $y = $x > 0 ? $x : throw new Low(); } catch (Low) { $y = step($o, 1, 5); } return $y;'];
        yield 'throw expression passing finally' => ['try { return $x > 0 ? step($o, 1, $x) : throw new Low(); } finally { step($o, 2, 0); }'];
        yield 'exception of a call in a skipped operand' => ['return $x > 0 && risky($x - 2) >= 0 ? 1 : 0;'];
        yield 'caught exception of a conditional call' => ['try { return $x < 2 ? risky($x) : 9; } catch (Low) { return 8; }'];

        yield 'conditions of elseif' => ['if ($x > 1 && step($o, 1, $x) > 2) { return 1; } elseif ($x > 0 || step($o, 2, $x) === 0) { return 2; } else { return 3; }'];
        yield 'loop condition' => ["\$i = 0;\n/** @invariant \$i >= 0 && \$i <= 3 && (\$x > 3 || \$x < 1 || \$i <= \$x) && (\$x > 0 || \$i === 0) && \$o->n === 0 @variant 3 - \$i */\nwhile (\$i < 3 && risky(\$i) < \$x) { \$i++; } return \$i;"];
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

        yield 'precondition where the operand is evaluated' => [$unknown, 'precondition', 'return $x >= 0 && pred($x) > 0 ? 1 : 0;'];
        yield 'safety where the outcome is evaluated' => [$unknown, 'Cannot establish operation safety.', 'return $x >= 0 ? \intdiv(1, $x) : 0;'];
        yield 'safety where the outcome is skipped' => [VerificationStatus::Verified, '', 'return $x > 0 ? \intdiv(1, $x) : 0;'];
        yield 'safety of an outcome beside one with effects' => [$unknown, 'Cannot establish operation safety.', 'return $x > 3 ? pred($x) : \intdiv(1, $x) + 1;'];
        yield 'safety of a condition before effects' => [$unknown, 'Cannot establish operation safety.', '\intdiv(1, $x) > 0 && ($x = 2) > 0; return 1;'];
        yield 'undefined variable where the outcome is evaluated' => [$unknown, 'Cannot establish variable initialization.', 'return $x > 0 ? $y : 0;'];
        yield 'undefined variable in a condition' => [$unknown, 'Cannot establish variable initialization.', 'return $y ?: 0;'];
        yield 'undeclared exception' => [$unknown, 'Cannot establish exception coverage.', 'return $x > 0 ? $x : throw new Low();'];
        yield 'unreachable throw' => [VerificationStatus::Verified, '', 'return $x * 0 === 0 ? 1 : throw new Low();', '$result === 1', 'int $x'];
        yield 'throwing another value' => [$unknown, 'Unsupported throw of Int', 'return $x > 0 ? 1 : throw $x;'];
        yield 'unrelated outcome types' => [$unknown, 'Int and Bool have no common type', 'return $x > 0 ? 1 : false;'];
        yield 'operand PHP may read before or after an update' => [$unknown, 'Unsupported evaluation order', 'return $x + ($x > 0 ? ($x = 1) : 2);'];
        yield 'offset updating the array it reads' => [$unknown, 'Unsupported evaluation order', '$a = [1]; return $a[($a = [2])[0]] ?? 3;'];
        yield 'property write inside a condition' => [$unknown, 'Unsupported property write', '$x > 0 && ($o->n = 1); return 1;', 'true', 'int $x, Log $o'];
        yield 'throw in a contract' => [$unknown, 'Expr_Throw', 'return 1;', '$x > 0 ? true : throw new Low()'];
        yield 'undefined contract operand' => [$unknown, 'Cannot establish contract well-definedness.', 'return 1;', '$x > 0 ? true : \intdiv(1, $x) < 2'];
        yield 'ternary in a contract' => [VerificationStatus::Verified, '', 'return $x > 0 ? $x : 0;', '$result === ($x > 0 ? $x : 0)'];
    }
}
