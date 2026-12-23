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
 * Foreach over arrays: copy semantics, insertion order, keys, `\PHPVerify\position()`, intrinsic termination and nesting.
 */
final class ForeachTest extends TestCase
{
    private const string COUNTED = '$n === \PHPVerify\position()';

    #[DataProvider('cases')]
    public function testForeach(string $source, VerificationStatus $expected, ?string $message = null): void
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
        $unknown = VerificationStatus::Unknown;
        $list = '@param list<int> $a';
        $counted = self::COUNTED;

        yield 'counting a list' => [self::doc($list, '$n = 0; /** @invariant ' . $counted . ' */ foreach ($a as $v) { $n++; } return $n;', '$result === \count($a)'), $verified];
        yield 'counting without a measure terminates' => [self::doc('@param array<string, int> $a', '$n = 0; /** @invariant ' . $counted . ' */ foreach ($a as $k => $v) { $n++; } return $n;', '$result === \count($a)'), $verified];
        yield 'a wrong count is disproved' => [self::doc($list, '$n = 0; /** @invariant ' . $counted . ' */ foreach ($a as $v) { $n++; } return $n;', '$result === \count($a) + 1'), $unknown, 'Postconditions do not follow from the loop invariants.'];
        yield 'an unprovable invariant is unknown' => [self::doc($list, '$n = 0; /** @invariant $n === 0 */ foreach ($a as $v) { $n++; } return $n;', 'true'), $unknown, 'Cannot establish loop invariant preservation.'];
        yield 'an invariant false on entry is unknown' => [self::doc($list, '$n = 1; /** @invariant ' . $counted . ' */ foreach ($a as $v) { $n++; } return $n;', 'true'), $unknown, 'Cannot establish loop invariant initialization.'];
        yield 'values keep their domain' => [self::doc($list, '$max = 0; /** @invariant $max >= 0 */ foreach ($a as $v) { if ($v > $max) { $max = $v; } } return $max;', '$result >= 0'), $verified];
        yield 'the empty literal is not iterated' => [self::fn('foreach ([] as $v) { return 1; } return 0;', '$result === 0'), $verified];
        yield 'a literal is iterated in order' => [self::fn(
            '$s = 0; /** @invariant ($s === 0 && \PHPVerify\position() === 0) || ($s === 1 && \PHPVerify\position() === 1) || ($s === 3 && \PHPVerify\position() === 2) || ($s === 6 && \PHPVerify\position() === 3) */ foreach ([1, 2, 3] as $v) { $s += $v; } return $s;',
            '$result === 6',
        ), $verified];
        yield 'keys follow insertion order' => [self::fn(
            '$a = ["b" => 1, "a" => 2]; $first = ""; /** @invariant (\PHPVerify\position() === 0 && $first === "") || (\PHPVerify\position() >= 1 && $first === "b") */ foreach ($a as $k => $v) { if ($first === "") { $first = "" . $k; } } return $first;',
            '$result === "b"',
            'string',
        ), $verified];
        yield 'each iteration sees its own key' => [self::fn(
            '$last = ""; /** @invariant (\PHPVerify\position() === 0 && $last === "") || (\PHPVerify\position() === 1 && $last === "b") || (\PHPVerify\position() === 2 && $last === "a") */ foreach (["b" => 1, "a" => 2] as $k => $v) { $last = "" . $k; } return $last;',
            '$result === "a"',
            'string',
        ), $verified];
        yield 'the code after an empty loop runs' => [self::fn('foreach ([] as $v) { } return 0;', '$result === 1'), VerificationStatus::Disproved];
        yield 'foreach inside a while loop' => [self::fn(<<<'PHP'
            $i = 0;
            /** @invariant $i >= 0 && $i <= 2 @variant 2 - $i */
            while ($i < 2) {
                /** @invariant true */
                foreach ([1, 2] as $v) { }
                $i++;
            }
            return $i;
            PHP, '$result === 2'), $verified];
        yield 'keys are ints or strings as stored' => [self::fn(
            '$hits = 0; /** @invariant $hits >= 0 && $hits <= \PHPVerify\position() */ foreach (["7" => 1, "x" => 2] as $k => $v) { if ($k === 7 || $k === "x") { $hits++; } } return $hits;',
            '$result >= 0',
        ), $verified];
        yield 'numeric string keys are not strings' => [self::fn(
            '$hits = 0; /** @invariant $hits === 0 */ foreach (["7" => 1] as $k => $v) { if ($k === "7") { $hits++; } } return $hits;',
            '$result === 0',
        ), $verified];
        yield 'keys can be stored in arrays' => [self::fn(
            '/** @var list<array-key> $keys */ $keys = []; /** @invariant \\PHPVerify\\position() === 0 && $keys === [] && \\PHPVerify\\nextKey($keys) === 0 */ foreach (["5" => 2, "a" => 1] as $k => $v) { $keys[] = $k; break; } $m = [5 => 9]; return $m[$keys[0]];',
            '$result === 9',
        ), $verified];
        yield 'strings and keys share an array-key list' => [self::fn(
            '/** @var list<array-key> $keys */ $keys = []; /** @invariant \\PHPVerify\\position() === 0 && $keys === [] && \\PHPVerify\\nextKey($keys) === 0 */ foreach (["5" => 1] as $k => $v) { $keys[] = "5"; $keys[] = $k; break; } return \\count($keys);',
            '$result === 2',
        ), $verified];
        yield 'a string element and a key it converts to stay distinct' => [self::fn(
            '/** @var list<array-key> $keys */ $keys = []; /** @invariant \\PHPVerify\\position() === 0 && $keys === [] && \\PHPVerify\\nextKey($keys) === 0 */ foreach (["5" => 1] as $k => $v) { $keys[] = "5"; $keys[] = $k; break; } if ($keys[0] === $keys[1]) { return 1; } return 0;',
            '$result === 0',
        ), $verified];
        yield 'a key variable can be reassigned in the body' => [self::fn(
            '/** @invariant true */ foreach (["a" => 1] as $k => $v) { $k = "5"; } return 1;',
            '$result === 1',
        ), $verified];
        yield 'a key variable cannot take a string across iterations' => [self::fn(
            '/** @invariant true */ foreach (["a" => 1] as $k => $v) { $i = 0; /** @invariant $i >= 0 && $i <= 1 @variant 1 - $i */ while ($i < 1) { $k = "5"; $i++; } } return 1;',
            'true',
        ), $unknown, 'changes from array-key to String'];
        yield 'a key variable havocked by a loop stays a stored key' => [self::fn(
            '$r = 0; /** @invariant $r === 0 */ foreach (["a" => 1] as $k => $v) { $i = 0; /** @invariant $i >= 0 && $i <= 1 && $r === 0 @variant 1 - $i */ while ($i < 1) { /** @invariant true */ foreach (["b" => 2] as $k => $w) { } $i++; } if ($k === "5") { $r = 1; } } return $r;',
            '$result === 0',
        ), $verified];
        yield 'keys read their own elements' => [self::doc('@param array<string, int> $a', '$s = 0; /** @invariant $s >= 0 */ foreach ($a as $k => $v) { if ($a[$k] === $v) { $s = 1; } } return $s;', '$result >= 0'), $verified];
        yield 'arithmetic on keys is unknown' => [self::doc($list, '$s = 0; /** @invariant true */ foreach ($a as $k => $v) { $s = $k + 1; } return 1;', 'true'), $unknown, 'Expected Int, got array-key.'];
        yield 'the loop iterates a copy' => [self::fn('$a = [1, 2]; $n = 0; /** @invariant ' . $counted . ' */ foreach ($a as $v) { $a = []; $n++; } return $n;', '$result === 2'), $verified];
        yield 'growing the variable does not extend the loop' => [self::fn('$a = [1, 2]; $n = 0; /** @invariant ' . $counted . ' */ foreach ($a as $v) { $a = [5, 6, 7]; $n++; } return $n;', '$result === 2'), $verified];
        yield 'break leaves early' => [self::doc($list, '$n = 0; /** @invariant ' . $counted . ' */ foreach ($a as $v) { if ($v === 0) { break; } $n++; } return $n;', '$result <= \count($a)'), $verified];
        yield 'continue keeps counting' => [self::doc($list, '$n = 0; /** @invariant $n <= \PHPVerify\position() && $n >= 0 */ foreach ($a as $v) { if ($v === 0) { continue; } $n++; } return $n;', '$result <= \count($a)'), $verified];
        yield 'nested loops have their own positions' => [self::doc($list, <<<'PHP'
            $n = 0;
            /** @invariant $n === 3 * \PHPVerify\position() */
            foreach ($a as $v) {
                $m = 0;
                /** @invariant $m === \PHPVerify\position() */
                foreach ([1, 2, 3] as $w) { $m++; }
                $n += $m;
            }
            return $n;
            PHP, '$result === 3 * \count($a)', '\count($a) <= 1000'), $verified];
        yield 'continue 2 advances the outer loop' => [self::doc($list, <<<'PHP'
            $n = 0;
            /** @invariant $n === \PHPVerify\position() */
            foreach ($a as $v) {
                $n++;
                /** @invariant true */
                foreach ([1, 2] as $w) { continue 2; }
            }
            return $n;
            PHP, '$result === \count($a)'), $verified];
        yield 'the position is hidden after the loop' => [self::fn('/** @invariant true */ foreach ([1] as $v) { } /** @invariant $i >= 0 && $i <= 1 @variant 1 - $i */ for ($i = 0; $i < 1; $i++) { } return 1;', '$result === 1'), $verified];
        yield 'the value variable is potentially initialized after the loop' => [self::doc($list, '/** @invariant true */ foreach ($a as $v) { } return $v ?? 0;', 'true'), $unknown, 'Cannot establish whether $v is initialized.'];
        yield 'a previous value variable keeps its type' => [self::doc($list, '$v = 0; /** @invariant true */ foreach ($a as $v) { } return $v;', 'true'), $verified];
        yield 'a value variable of another type is unknown' => [self::doc($list, '$v = "x"; /** @invariant true */ foreach ($a as $v) { } return 1;', 'true'), $unknown, 'changes from String to Int'];
        yield 'position outside a foreach invariant is unknown' => [self::fn('return 1;', '\PHPVerify\position() === 0'), $unknown, '\PHPVerify\position() is only available in foreach invariants.'];
        yield 'position in program code is unknown' => [self::fn('foreach ([1] as $v) { return \PHPVerify\position(); } return 0;', 'true'), $unknown, 'Unsupported call to PHPVerify\position()'];
        yield 'foreach over an int is unknown' => [self::fn('foreach ($x as $v) { } return 1;', 'true'), $unknown, 'Unsupported foreach over Int.'];
        yield 'foreach by reference is unknown' => [self::fn('$a = [1]; foreach ($a as &$v) { } return 1;', 'true'), $unknown, 'Unsupported statement'];
        yield 'foreach with list destructuring is unknown' => [self::fn('foreach ([[1]] as [$v]) { } return 1;', 'true'), $unknown, 'Unsupported statement'];
        yield 'the same key and value variable is unknown' => [self::fn('foreach ([1] as $v => $v) { } return 1;', 'true'), $unknown, 'Unsupported statement'];
        yield 'an explicit measure is still checked' => [self::doc($list, '/** @invariant true @variant 5 */ foreach ($a as $v) { } return 1;', 'true'), $unknown, 'Cannot establish termination.'];
    }

    #[DataProvider('phpCases')]
    public function testModelAgreesWithPhp(string $body): void
    {
        // Fixed test bodies, mirroring PhpExecutionComparisonTest: PHP executes the body whose result the model verifies.
        $result = eval("return (static function (int \$x): string|int { {$body} })(0);");
        $source = self::fn($body, '$result === ' . str_replace("'", '"', var_export($result, true)), get_debug_type($result));

        self::assertSame(VerificationStatus::Verified, $this->verify($source)->status, $source);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function phpCases(): iterable
    {
        yield 'last key' => ['$last = ""; /** @invariant (\PHPVerify\position() === 0 && $last === "") || (\PHPVerify\position() === 1 && $last === "b") || (\PHPVerify\position() === 2 && $last === "7") */ foreach (["b" => 1, "7" => 2] as $k => $v) { $last = "" . $k; } return $last;'];
        yield 'copy iteration' => ['$a = [1, 2]; $n = 0; /** @invariant ' . self::COUNTED . ' && ((\PHPVerify\position() === 0 && \count($a) === 2) || (\PHPVerify\position() > 0 && \count($a) === 3)) */ foreach ($a as $v) { $a = [5, 6, 7]; $n++; } return $n * 10 + count($a);'];
        yield 'append after unset' => ['$a = [1, 2, 3]; unset($a[2]); $n = 0; /** @invariant ' . self::COUNTED . ' */ foreach ($a as $v) { $n++; } $a[] = $n; return count($a) * 10 + ($a[3] ?? 0);'];
    }

    private static function fn(string $body, string $ensures, string $return = 'int'): string
    {
        return "<?php\n#[\\PHPVerify\\Ensures('{$ensures}')]\nfunction subject(int \$x): {$return} {\n{$body}\n}\n";
    }

    private static function doc(string $tags, string $body, string $ensures, ?string $requires = null): string
    {
        $precondition = $requires === null ? '' : "#[\\PHPVerify\\Requires('{$requires}')]\n";

        return "<?php\n/**\n * {$tags}\n */\n{$precondition}#[\\PHPVerify\\Ensures('{$ensures}')]\nfunction subject(array \$a): int {\n{$body}\n}\n";
    }

    private function verify(string $source): VerificationResult
    {
        $results = (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))->verify($source);
        self::assertCount(1, $results);

        return $results[0];
    }
}
