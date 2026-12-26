<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\VerificationStatus;

require_once __DIR__ . '/PhpComparisonTestCase.php';

/**
 * Switch statements and loose comparisons, compared with PHP.
 */
final class SwitchTest extends PhpComparisonTestCase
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
        $loop = static fn (string $body, string $invariant): string => "\$i = 0;\n/** @invariant \$i >= 0 && \$i <= 3 && ({$invariant}) @variant 3 - \$i */\nwhile (\$i < 3) { \$i++; {$body} } return \$i;";

        yield 'cases with breaks' => ['$r = 0; switch ($x) { case 0: $r = 1; break; case 1: $r = 2; break; default: $r = 3; } return $r;'];
        yield 'returning cases' => ['switch ($x) { case 0: return 10; case 1: return 11; } return 12;'];
        yield 'fallthrough' => ['switch ($x) { case 0: step($o, 1, 0); case 1: step($o, 2, 0); break; case 2: step($o, 3, 0); } return 1;'];
        yield 'grouped cases' => ['switch ($x) { case 0: case 2: return 1; case 1: case 3: return 2; default: return 3; }'];
        yield 'default first' => ['switch ($x) { default: step($o, 1, 0); case 0: step($o, 2, 0); break; case 1: step($o, 3, 0); } return 1;'];
        yield 'default in the middle' => ['switch ($x) { case 0: step($o, 1, 0); default: step($o, 2, 0); case 1: step($o, 3, 0); } return 1;'];
        yield 'default last without break' => ['switch ($x) { case 0: step($o, 1, 0); default: step($o, 2, 0); } return 1;'];
        yield 'no case matches' => ['$r = 7; switch ($x) { case 0: $r = 1; } return $r;'];
        yield 'no cases' => ['switch (step($o, 1, $x)) {} return 1;'];
        yield 'duplicate cases enter the first' => ['switch ($x) { case 1: return 1; case 1: return 2; } return 3;'];
        yield 'subject evaluated once' => ['switch (step($o, 1, $x)) { case 0: return 1; case 1: return 2; case 2: return 3; } return 4;'];
        yield 'conditions evaluated until one matches' => ['switch ($x) { case step($o, 1, 0): return 1; case step($o, 2, 1): return 2; default: return 3; }'];
        yield 'default evaluates every condition' => ['switch ($x) { case step($o, 1, 0): return 1; default: return step($o, 3, 3); case step($o, 2, 1): return 2; }'];
        yield 'switch on true' => ['switch (true) { case $x > 1: return 1; case $x > 0: return 2; default: return 3; }'];
        yield 'switch on true with truthy integers' => ['switch (true) { case $x: return 1; default: return 3; }'];
        yield 'switch on a boolean' => ['switch ($x) { case 1: return 1; case 0: return 2; } return 3;', 'bool', [true, false]];
        yield 'switch on a nullable compares null with zero' => ['switch ($x) { case 0: return 1; case null: return 2; default: return 3; }', '?int', [null, 0, 1]];
        yield 'switch on a string' => ['switch ($x) { case "a": return 1; case "": return 2; default: return 3; }', 'string', ['', '0', 'a', 'A', ' ']];
        yield 'throwing condition' => ['switch (2) { case risky($x): return 1; default: return 2; }'];
        yield 'throwing case' => ['switch ($x) { case 0: throw new Low(); case 1: step($o, 1, 0); default: throw new High(); case 2: return 1; }'];
        yield 'precondition established by the case' => ['switch (true) { case $x > 0: return pred($x); default: return 0; }'];
        yield 'undefined variable in a condition not reached' => ['if ($x !== 0) { $y = 1; } switch ($x) { case 0: return 5; case $y: return 6; default: return 7; }'];
        yield 'variable assigned by some cases' => ['switch ($x) { case 0: $y = 1; break; default: $y = 2; } return $y;'];
        yield 'subject changed by a case' => ['switch ($x) { case 0: $x = 1; case 1: return $x; default: return 5; }'];

        yield 'continue leaves a switch' => ['switch ($x) { case 0: step($o, 1, 0); continue; default: step($o, 2, 0); } return 1;'];
        yield 'break inside a condition of a case' => ['switch ($x > 0) { case true: if ($x > 1) { break; } step($o, 1, 0); case false: step($o, 2, 0); } return 1;'];
        yield 'nested switch' => ['switch ($x > 0) { case true: switch ($x) { case 1: step($o, 1, 0); break; case 2: break 2; } step($o, 2, 0); case false: step($o, 3, 0); } return 1;'];
        yield 'continue two levels of switches' => ['switch ($x > 0) { case true: switch ($x) { case 1: continue 2; } step($o, 2, 0); case false: step($o, 3, 0); } return 1;'];
        yield 'break of a switch in a loop' => [$loop('switch ($x) { case 0: break; default: }', '$o->n === 0')];
        yield 'break of the loop around a switch' => [$loop('switch ($x) { case $i: break 2; default: }', '$o->n === 0 && ($x < 1 || $x > $i || $i === 0)')];
        yield 'continue of the loop around a switch' => [$loop('switch ($x) { case 1: continue 2; default: break; } return 9;', '$o->n === 0 && ($x === 1 || $i === 0)')];
        yield 'variables only a switch in a loop changes' => ['$s = $t = 0; ' . $loop('switch (1 - ($t = 1)) { case $x: $s = 2; }', '$t <= 1 && $s <= 2 && $s >= 0 && $t >= 0 && $o->n === 0 && ($x === 0 || $s === 0) && ($i === 0 || $t === 1) && ($i === 0 || $x !== 0 || $s === 2)')];
        yield 'loop in a case' => ["\$i = 0; switch (\$x) { case 1:\n/** @invariant \$i >= 0 && \$i <= 1 && \$o->n === 0 && \$x === 1 @variant 3 - \$i */\nwhile (\$i < 3) { \$i++; if (\$i === 2) { break 2; } } step(\$o, 1, 0); default: step(\$o, 2, 0); } return 1;"];
        yield 'switch in finally' => ['try { return $x; } finally { switch ($x) { case 0: step($o, 1, 0); break; default: step($o, 2, 0); } }'];
        yield 'break passing finally' => ['switch ($x) { case 0: try { break; } finally { step($o, 1, 0); } default: step($o, 2, 0); } return 1;'];
        yield 'exception caught around a switch' => ['try { switch ($x) { case 0: throw new Low(); default: step($o, 1, 0); } } catch (Low) { step($o, 2, 0); } return 1;'];

        yield 'equal integers' => ['return $x == 1 ? 1 : 2;'];
        yield 'different integers' => ['return $x != 1 ? 1 : 2;'];
        yield 'not equal with angle brackets' => ['return $x <> 1 ? 1 : 2;'];
        yield 'integer and boolean' => ['return $x == true ? 1 : 2;'];
        yield 'integer and null' => ['return $x == null ? 1 : 2;'];
        yield 'nullable and integer' => ['return $x == 0 ? 1 : 2;', '?int', [null, 0, 1]];
        yield 'nullable and boolean' => ['return $x == false ? 1 : 2;', '?int', [null, 0, 1]];
        yield 'nullable and nullable' => ['return $x == maybe($x ?? 1) ? 1 : 2;', '?int', [null, -1, 0, 1]];
        yield 'string and null' => ['return $x == null ? 1 : 2;', 'string', ['', '0', 'a']];
        yield 'null and string' => ['return null == $x ? 1 : 2;', 'string', ['', '0', 'a']];
        yield 'nullable string and null' => ['return $x == null ? 1 : 2;', '?string', [null, '', '0', 'a']];
        yield 'nullable string and empty string' => ['return $x == "" ? 1 : 2;', '?string', [null, '', '0', 'a']];
        yield 'string and boolean' => ['return $x == true ? 1 : 2;', 'string', ['', '0', '00', 'a']];
        yield 'string and a literal that is not numeric' => ['return "1x" == $x ? 1 : 2;', 'string', ['1', '1x', '1X', '01x', '']];
        yield 'array and null' => ['$a = $x > 0 ? [$x] : []; return $a == null ? 1 : 2;'];
        yield 'array and boolean' => ['$a = $x > 0 ? [$x] : []; return $a == true ? 1 : 2;'];
        yield 'object and null' => ['return $o == null ? 1 : $x;'];
        yield 'effects of both operands' => ['return step($o, 1, $x) == step($o, 2, 1) ? 1 : 2;'];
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

        yield 'integer and string' => [$unknown, 'Unsupported loose comparison of Int and String.', 'return $x == "1" ? 1 : 2;'];
        yield 'two strings' => [$unknown, 'Unsupported loose comparison of String and String.', 'return $x == $y ? 1 : 2;', 'true', 'string $x, string $y'];
        yield 'numeric string literal' => [$unknown, 'Unsupported loose comparison of String and String.', 'return $x == "10" ? 1 : 2;', 'true', 'string $x'];
        yield 'numeric string literal with white space' => [$unknown, 'Unsupported loose comparison of String and String.', 'return $x == " 1 " ? 1 : 2;', 'true', 'string $x'];
        yield 'array key and null' => [$unknown, 'Unsupported loose comparison', '$n = 0; /** @invariant true */ foreach ([$x => 1] as $k => $v) { if ($k == null) { $n = 1; } } return 1;'];
        yield 'two arrays' => [$unknown, 'Unsupported loose comparison', 'return [$x] == [1] ? 1 : 2;'];
        yield 'two objects' => [$unknown, 'Unsupported loose comparison of Log and Log.', 'return $a == $b ? 1 : 2;', 'true', 'Log $a, Log $b'];
        yield 'case of another type' => [$unknown, 'Unsupported loose comparison of Int and String.', 'switch ($x) { case "1": return 1; } return 2;'];
        yield 'subject changed by a condition' => [$unknown, 'Unsupported evaluation order', 'switch ($x) { case ($x = 2): return 1; case 2: return 2; } return 3;'];
        yield 'too many levels' => [$unknown, 'Unsupported break 2: only 1 enclosing loops or switches.', 'switch ($x) { case 1: break 2; } return 1;'];
        yield 'falling into a missing return' => [$unknown, 'return', 'switch ($x) { case 1: return 1; default: }'];
        yield 'exhaustive switch' => [$verified, '', 'switch (true) { case $x > 0: return 1; case $x <= 0: return 2; }', '$result === ($x > 0 ? 1 : 2)'];
        yield 'safety of the subject' => [$unknown, 'Cannot establish operation safety.', 'switch (\intdiv(6, $x)) { default: return 1; }'];
        yield 'safety of the subject where the switch is reached' => [$verified, '', 'if ($x === 0) { return 1; } switch (\intdiv(6, $x)) { default: return 1; }'];
        yield 'safety of a case not entered' => [$verified, '', 'switch ($x) { case 0: return 0; default: return \intdiv(1, $x); }'];
        yield 'safety of a case fallen into' => [$unknown, 'Cannot establish operation safety.', 'switch ($x) { case 0: default: return \intdiv(1, $x); }'];
        yield 'loose comparison in a contract' => [$verified, '', 'return $x === 0 ? 1 : 0;', '$result == ($x == false)'];
    }
}
