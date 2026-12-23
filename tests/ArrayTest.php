<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Contract\PhpDoc\PhpDocReader;
use PHPVerify\Contract\PhpDoc\PhpDocTypeParser;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * PHP arrays as ordered maps: literals, keys, reads, writes, appends, unset, presence, declarations and contracts.
 */
final class ArrayTest extends TestCase
{
    /** Loop after which $a is potentially initialized. */
    private const string POTENTIAL = '$i = 0; /** @invariant $i >= 0 && $i <= 2 @variant 2 - $i */ while ($i < 2) { $a = [1]; $i++; } ';

    #[DataProvider('cases')]
    public function testArrays(string $source, VerificationStatus $expected, ?string $message = null): void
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
        $safety = 'Cannot establish operation safety.';

        yield 'literal count and read' => [self::fn('int $x', 'bool', '$a = [10, 20, 30]; return count($a) === 3 && $a[1] === 20;'), $verified];
        yield 'empty literal' => [self::fn('int $x', 'bool', '$a = []; return count($a) === 0 && empty($a) && $a === [];'), $verified];
        yield 'canonical numeric string keys become ints' => [self::fn('int $x', 'bool', '$a = ["5" => 1, "-3" => 2]; return array_key_exists(5, $a) && array_key_exists(-3, $a) && array_is_list([0 => 1, "1" => 2]);'), $verified];
        yield 'non-canonical numeric strings stay strings' => [self::fn('int $x', 'bool', '$a = ["05" => 1, "-0" => 2, "+1" => 3, " 1" => 4]; return !array_key_exists(5, $a) && !array_key_exists(0, $a) && !array_key_exists(1, $a) && count($a) === 4;'), $verified];
        yield 'integer keys match their canonical strings' => [self::fn('int $x', 'bool', '$a = [7 => 1]; return isset($a["7"]) && !isset($a["7.0"]);'), $verified];
        yield 'out-of-range numeric strings stay strings' => [self::fn('int $x', 'bool', '$a = ["9223372036854775808" => 1]; return count($a) === 1 && !array_is_list($a);'), $verified];
        yield 'numeric strings at the int bounds become ints' => [self::fn('int $x', 'bool', '$a = ["-9223372036854775808" => 1, "9223372036854775807" => 2, "-9223372036854775809" => 3]; return array_key_exists(-9223372036854775807 - 1, $a) && array_key_exists(9223372036854775807, $a) && count($a) === 3;'), $verified];
        yield 'appending after an out-of-range numeric string key starts at zero' => [self::fn('int $x', 'bool', '$a = ["9223372036854775808" => 1]; $a[] = 2; return array_key_exists(0, $a);'), $verified];
        yield 'appending to the empty array infers the element type' => [self::fn('int $x', 'bool', '$a = []; $a[] = 1; return $a === [1];'), $verified];
        yield 'element write on each branch path' => [self::fn('int $x', 'int', 'if ($x > 0) { $a = [1]; } $a[] = 2; return count($a);', '$result >= 1'), $verified];
        yield 'element write to a potentially initialized variable is unknown' => [self::fn('int $x', 'int', self::POTENTIAL . '$a[] = 2; return 1;', 'true'), $unknown, 'Cannot establish whether $a is initialized.'];
        yield 'unset of an element of a potentially initialized variable' => [self::fn('int $x', 'int', self::POTENTIAL . 'unset($a[0]); return 1;', '$result === 1'), $verified];
        yield 'unset with an unsafe offset is unknown' => [self::fn('int $x', 'int', '$a = [1]; unset($a[$x + 1]); return 1;', 'true'), $unknown, $safety];
        yield 'duplicate keys replace in place' => [self::fn('int $x', 'bool', '$a = ["a" => 1, "b" => 2, "a" => 3]; return $a === ["a" => 3, "b" => 2];'), $verified];
        yield 'identity depends on order' => [self::fn('int $x', 'bool', 'return [1, 2] !== [1 => 2, 0 => 1] && [1, 2] === [0 => 1, 1 => 2];'), $verified];
        yield 'identity of nullable elements' => [self::fn('int $x', 'bool', 'return [null, 1] === [null, 1] && [1, null] !== [null, 1];'), $verified];
        yield 'appending' => [self::fn('int $x', 'bool', '$a = [1, 2]; $a[] = 3; return $a === [1, 2, 3] && array_is_list($a);'), $verified];
        yield 'appending after the largest int key' => [self::fn('int $x', 'bool', '$a = [5 => 1, 2 => 2]; $a[] = 3; return array_key_exists(6, $a);'), $verified];
        yield 'appending after a negative key uses the next key' => [self::fn('int $x', 'bool', '$a = [-5 => 1]; $a[] = 2; return array_key_exists(-4, $a);'), $verified];
        yield 'appending after string keys only starts at zero' => [self::fn('int $x', 'bool', '$a = ["k" => 1]; $a[] = 2; return array_key_exists(0, $a);'), $verified];
        yield 'appending after unset does not reuse the key' => [self::fn('int $x', 'bool', '$a = [1, 2, 3]; unset($a[2]); $a[] = 9; return array_key_exists(3, $a) && !array_key_exists(2, $a);'), $verified];
        yield 'appending after the largest key is unknown' => [self::fn('int $x', 'int', '$a = [9223372036854775807 => 1]; $a[] = 2; return 1;', 'true'), $unknown, $safety];
        yield 'writing an existing key keeps the order' => [self::fn('int $x', 'bool', '$a = ["a" => 1, "b" => 2]; $a["a"] = 5; return $a === ["a" => 5, "b" => 2];'), $verified];
        yield 'writing a new key appends it' => [self::fn('int $x', 'bool', '$a = ["a" => 1]; $a["b"] = 2; $a[0] = 3; return $a === ["a" => 1, "b" => 2, 0 => 3];'), $verified];
        yield 'compound assignment of an element' => [self::fn('int $x', 'int', '$a = ["x" => 10]; $a["x"] += 2; $a["x"]++; return $a["x"];', '$result === 13'), $verified];
        yield 'postfix increment of an element' => [self::fn('int $x', 'int', '$a = [1]; $r = $a[0]++; return $r * 10 + $a[0];', '$result === 12'), $verified];
        yield 'symbolic offsets' => [self::fn('int $x', 'int', '$a = [1, 2]; $a[$x] = 5; return $a[$x];', '$result === 5'), $verified];
        yield 'element assignment creates an array' => [self::fn('int $x', 'bool', '$a[] = $x; $a["k"] = 1; return count($a) === 2 && $a[0] === $x;'), $verified];
        yield 'element assignment to null creates an array' => [self::fn('int $x', 'int', '$a = null; $a[3] = 1; return count($a);', '$result === 1'), $verified];
        yield 'arrays are values' => [self::fn('int $x', 'int', '$a = [1]; $b = $a; $b[] = 2; return count($a);', '$result === 1'), $verified];
        yield 'nested arrays' => [self::fn('int $x', 'int', '$a = [[1, 2], [3]]; $a[0][] = 9; $a[1][0] = 4; return $a[1][0];', '$result === 4'), $verified];
        yield 'appending to a nested array' => [self::fn('int $x', 'int', '$a = [[1, 2], [3]]; $a[0][] = 9; return $a[0][2] + count($a[0]);', '$result === 12'), $verified];
        yield 'nested comparison of identical arrays' => [self::fn('int $x', 'bool', '$a = [[1], []]; $a[1][] = 2; return $a === [[1], [2]];'), $verified];
        yield 'writing below a missing element is unknown' => [self::fn('int $x', 'int', '$a = [[1]]; $a[5][] = 2; return 1;', 'true'), $unknown, $safety];
        yield 'reading a missing key is unknown' => [self::fn('int $x', 'int', '$a = [1, 2]; return $a[5];', 'true'), $unknown, $safety];
        yield 'reading an element of a symbolic offset is unknown' => [self::fn('int $x', 'int', '$a = [1, 2]; return $a[$x];', 'true'), $unknown, $safety];
        yield 'reading a guarded symbolic offset' => [self::fn('int $x', 'int', '$a = [1, 2]; if ($x >= 0 && $x <= 1) { return $a[$x]; } return 0;', '$result >= 0 && $result <= 2'), $verified];
        yield 'incrementing a missing key is unknown' => [self::fn('int $x', 'int', '$a = [1]; $a["k"]++; return 1;', 'true'), $unknown];
        yield 'coalescing a missing key' => [self::fn('int $x', 'int', '$a = [1, 2]; return $a[5] ?? 7;', '$result === 7'), $verified];
        yield 'coalescing a nested missing key' => [self::fn('int $x', 'int', '$a = [[1]]; return ($a[0][0] ?? 5) + ($a[3][0] ?? 5) + ($b[0] ?? 5);', '$result === 11'), $verified];
        yield 'isset and array_key_exists differ on null' => [self::fn('int $x', 'bool', '$a = ["k" => null]; return !isset($a["k"]) && array_key_exists("k", $a) && key_exists("k", $a);'), $verified];
        yield 'empty of elements' => [self::fn('int $x', 'bool', '$a = [0, 1]; return empty($a[0]) && !empty($a[1]) && empty($a[2]);'), $verified];
        yield 'unset of an element' => [self::fn('int $x', 'bool', '$a = [1, 2, 3]; unset($a[1]); return count($a) === 2 && !isset($a[1]) && $a[2] === 3 && !array_is_list($a);'), $verified];
        yield 'unset keeps the order of the others' => [self::fn('int $x', 'bool', '$a = ["x" => 1, "y" => 2, "z" => 3]; unset($a["y"]); $a["y"] = 4; return $a === ["x" => 1, "z" => 3, "y" => 4];'), $verified];
        yield 'unset of a missing key or variable' => [self::fn('int $x', 'int', '$a = [1, 2]; unset($a[7], $b[1]); return count($a);', '$result === 2'), $verified];
        yield 'unset of a string offset is unknown' => [self::fn('string $s', 'string', 'unset($s[0]); return $s;', 'true'), $unknown, 'Unsupported unset of an offset of String.'];
        yield 'nested unset is unknown' => [self::fn('int $x', 'int', '$a = [[1]]; unset($a[0][0]); return 1;', 'true'), $unknown, 'Unsupported statement'];
        yield 'mixed element types are unknown' => [self::fn('int $x', 'int', '$a = [1, "x"]; return 1;', 'true'), $unknown, 'Unsupported array literal: its values have no common type.'];
        yield 'storing another element type is unknown' => [self::fn('int $x', 'int', '$a = [1]; $a[] = "x"; return 1;', 'true'), $unknown, 'Unsupported element of type String in array<Int>.'];
        yield 'nullable elements' => [self::fn('int $x', 'bool', '$a = [1, null]; $a[] = 3; $a[] = null; return count($a) === 4 && !isset($a[1]);'), $verified];
        yield 'Boolean keys are unknown' => [self::fn('int $x', 'int', '$a = [true => 1]; return 1;', 'true'), $unknown, 'Unsupported array key of type Bool.'];
        yield 'array to string conversion is unknown' => [self::fn('int $x', 'string', 'return "" . [1];', 'true'), $unknown, 'Unsupported conversion of an array to a string.'];
        yield 'offset write to an int is unknown' => [self::fn('int $x', 'int', '$x[0] = 1; return 1;', 'true'), $unknown, 'Unsupported offset write to Int.'];
        yield 'count of an int is unknown' => [self::fn('int $x', 'int', 'return count($x);', 'true'), $unknown, 'Unsupported argument of type Int to count().'];
        yield 'list parameter read within bounds' => [self::doc('@param list<int> $a', 'array $a', 'int', 'return $a[0];', '$result === $a[0]', '\count($a) > 0'), $verified];
        yield 'list parameter read without bounds is unknown' => [self::doc('@param list<int> $a', 'array $a', 'int', 'return $a[0];', 'true'), $unknown, $safety];
        yield 'list parameter last element' => [self::doc('@param list<int> $a', 'array $a', 'int', 'return $a[count($a) - 1];', 'true', '\count($a) > 0'), $verified];
        yield 'non-empty list parameter' => [self::doc('@param non-empty-list<int> $a', 'array $a', 'int', 'return $a[0];', 'true'), $verified];
        yield 'map parameter presence' => [self::doc('@param array<string, int> $m', 'array $m', 'int', 'if (isset($m["k"])) { return $m["k"]; } return 0;', '\array_key_exists("k", $m) || $result === 0'), $verified];
        yield 'string-keyed parameter has no int keys' => [self::doc('@param array<string, int> $m', 'array $m', 'bool', 'return array_key_exists(0, $m);', '$result === false'), $verified];
        yield 'map parameter may lack a key' => [self::doc('@param array<string, int> $m', 'array $m', 'bool', 'return isset($m["k"]);', '$result === true'), $disproved];
        yield 'nullable list parameter' => [self::doc('@param ?list<int> $a', '?array $a', 'int', 'if ($a === null) { return 0; } return 1;', '($result === 0) === ($a === null)'), $verified];
        yield 'count of a nullable array is unknown' => [self::doc('@param ?list<int> $a', '?array $a', 'int', 'return count($a);', 'true'), $unknown, 'Unsupported argument of type ?array<Int> to count().'];
        yield 'appending to an empty list need not give a list' => [self::doc("@param list<int> \$a\n * @return list<int>", 'array $a', 'array', '$a[] = $x; return $a;', '\array_is_list($result)', null, ', int $x'), $disproved];
        yield 'element values keep their domain' => [self::doc('@param list<int> $a', 'array $a', 'int', 'return $a[0] + 1;', 'true', '\count($a) > 0 && $a[0] < 100'), $verified];
        yield 'array parameter without PHPDoc is unknown' => [self::fn('array $a', 'int', 'return 1;', 'true'), $unknown, 'An array type needs a PHPDoc element type'];
        yield 'mismatched PHPDoc is unknown' => [self::doc('@param ?list<int> $a', 'array $a', 'int', 'return 1;', 'true'), $unknown, 'does not match the declared array type'];
        yield 'unsupported PHPDoc type is unknown' => [self::doc('@param list<float> $a', 'array $a', 'int', 'return 1;', 'true'), $unknown, 'Unsupported PHPDoc type: list<float>.'];
        yield 'loop over a list parameter' => [self::doc('@param list<int> $a', 'array $a', 'int', <<<'PHP'
            $i = 0; $n = count($a);
            /** @invariant $i >= 0 && $i <= $n && \count($a) === $n && \array_is_list($a) @variant $n - $i */
            while ($i < $n) { $a[$i] = 0; $i++; }
            return count($a);
            PHP, '$result === \count($a)'), $verified];
    }

    public function testCallsCheckDeclaredRefinements(): void
    {
        $source = <<<'PHP'
            <?php
            /** @param list<int> $a */
            #[\PHPVerify\Requires('\count($a) > 0')]
            #[\PHPVerify\Ensures('$result === $a[0]')]
            function first(array $a): int { return $a[0]; }
            #[\PHPVerify\Ensures('$result === 1')]
            function good(int $x): int { return first([1, 2]); }
            #[\PHPVerify\Ensures('true')]
            function notList(int $x): int { return first([5 => 1]); }
            #[\PHPVerify\Ensures('true')]
            function emptyArgument(int $x): int { return first([]); }
            PHP;

        $statuses = [];
        foreach ((new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))->verify($source) as $result) {
            $statuses[$result->name] = $result->status;
        }

        self::assertSame(
            ['first' => VerificationStatus::Verified, 'good' => VerificationStatus::Verified, 'notList' => VerificationStatus::Unknown, 'emptyArgument' => VerificationStatus::Unknown],
            $statuses,
        );
    }

    public function testPhpDocTypes(): void
    {
        $parser = new PhpDocTypeParser();
        $names = static fn (string $type): string => $parser->parse($type)->type->name() . '/' . count($parser->parse($type)->refinements);

        self::assertSame('array<Int>/1', $names('list<int>'));
        self::assertSame('array<?Int>/2', $names('non-empty-list<?int>'));
        self::assertSame('array<String>/1', $names('array<int, string>'));
        self::assertSame('array<Bool>/0', $names('array<int|string, bool>'));
        self::assertSame('array<array<Int>>/1', $names('array<string, list<int>>'));
        self::assertSame('?array<Int>/1', $names('list<int>|null'));
        self::assertSame(
            [['a' => 'list<int>', 'm' => 'array<int, string>'], 'non-empty-list<int>', ['x' => '?int']],
            [
                (new PhpDocReader())->parameters("/**\n * @param list<int> \$a The items.\n * @param array<int, string> \$m\n */"),
                (new PhpDocReader())->returnType('/** @return non-empty-list<int> */'),
                (new PhpDocReader())->variables('/** @var ?int $x */'),
            ],
        );
    }

    /**
     * @param list<string> $inputs Argument literals to try.
     */
    #[DataProvider('phpCases')]
    public function testModelAgreesWithPhp(string $body, array $inputs): void
    {
        // Fixed test bodies, mirroring PhpExecutionComparisonTest: PHP executes the same function the model verifies.
        $function = eval("return static function (array \$a): array { {$body} };");
        $outputs = array_map(static fn (string $input): string => self::literal($function(eval("return {$input};"))), $inputs);
        $ensures = implode(' || ', array_map(
            static fn (string $input, string $output): string => "(\$a === {$input} && \$result === {$output})",
            $inputs,
            $outputs,
        ));
        $requires = implode(' || ', array_map(static fn (string $input): string => "\$a === {$input}", $inputs));
        $source = self::doc("@param array<int|string, int> \$a\n * @return array<int|string, int>", 'array $a', 'array', $body, $ensures, $requires);

        self::assertSame(VerificationStatus::Verified, $this->verify($source)->status, $source);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function phpCases(): iterable
    {
        $inputs = ['[]', '[1]', '[3, 4, 5]', '[5 => 1, 2 => 3]', '["a" => 1, "7" => 2]'];

        yield 'counts and presence' => ['$b = [count($a)]; if (isset($a[0])) { $b[] = 1; } if (array_key_exists("7", $a)) { $b["7"] = 2; } return $b;', $inputs];
        yield 'writing existing and new keys' => ['$a[2] = 9; $a["a"] = 8; return $a;', $inputs];
        yield 'unset' => ['unset($a[0], $a["a"]); return $a;', $inputs];
        yield 'rebuilding from literals' => ['$b = [-2 => count($a)]; $b[] = 1; $b["1"] = 2; unset($b[-1]); $b[] = 3; return $b;', $inputs];
        yield 'coalescing elements' => ['return [($a[0] ?? -1), ($a["a"] ?? -1), ($a[7] ?? -1)];', $inputs];
    }

    /**
     * Writes an array of int values as a short-syntax literal with explicit keys and double-quoted string keys.
     *
     * @param array<int|string, int> $array Array PHP returned.
     */
    private static function literal(array $array): string
    {
        $items = array_map(
            static fn (int|string $key, int $value): string => (is_int($key) ? (string) $key : '"' . $key . '"') . " => {$value}",
            array_keys($array),
            $array,
        );

        return '[' . implode(', ', $items) . ']';
    }

    private static function fn(string $parameters, string $return, string $body, string $ensures = '$result === true'): string
    {
        return "<?php\n#[\\PHPVerify\\Ensures('{$ensures}')]\nfunction subject({$parameters}): {$return} {\n{$body}\n}\n";
    }

    private static function doc(string $tags, string $parameters, string $return, string $body, string $ensures, ?string $requires = null, string $more = ''): string
    {
        $precondition = $requires === null ? '' : "#[\\PHPVerify\\Requires('{$requires}')]\n";

        return "<?php\n/**\n * {$tags}\n */\n{$precondition}#[\\PHPVerify\\Ensures('{$ensures}')]\nfunction subject({$parameters}{$more}): {$return} {\n{$body}\n}\n";
    }

    private function verify(string $source): VerificationResult
    {
        $results = (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))->verify($source);
        self::assertCount(1, $results);

        return $results[0];
    }
}
