<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Semantics\BoundedIntegerSemantics;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Byte strings: literals, concatenation, length, offsets, presence and selected built-ins.
 */
final class StringTest extends TestCase
{
    public function testLiteralsAreEncodedByteWise(): void
    {
        self::assertSame('""', SmtBuilder::string(''));
        self::assertSame('"ab c~"', SmtBuilder::string('ab c~'));
        self::assertSame('"\u{22}\u{5c}\u{0}\u{a}\u{ff}\u{7f}"', SmtBuilder::string("\"\\\0\n\xff\x7f"));
        self::assertSame('"\u{c3}\u{a9}"', SmtBuilder::string('é'));
    }

    public function testDomainAdmitsOnlyBytesWithinTheIntegerRange(): void
    {
        $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $domain = (new ByteStringType())->domain('v_s', new BoundedIntegerSemantics());

        self::assertSame(SolverStatus::Unsatisfiable, $solver->check(['v_s' => 'String'], SmtBuilder::and($domain, '(> (str.to_code (str.at v_s 2)) 255)'))->status);
        self::assertSame(SolverStatus::Satisfiable, $solver->check(['v_s' => 'String'], SmtBuilder::and($domain, '(str.contains v_s "\u{ff}")'))->status);
        self::assertSame(SolverStatus::Unsatisfiable, $solver->check(['v_s' => 'String'], SmtBuilder::and($domain, '(> (str.len v_s) 9223372036854775807)'))->status);
    }

    #[DataProvider('cases')]
    public function testStrings(string $source, VerificationStatus $expected, ?string $message = null): void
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

        yield 'parameter returned unchanged' => [self::fn('string $s', 'string', 'return $s;', '$result === $s'), $verified];
        yield 'literal equality' => [self::fn('int $x', 'bool', 'return "ab" === \'ab\';', '$result === true'), $verified];
        yield 'concatenation' => [self::fn('string $a, string $b', 'string', 'return $a . $b;', '$result === $a . $b'), $verified];
        yield 'concatenation length' => [self::fn('string $a, string $b', 'int', 'return strlen($a . $b);', '$result === \\strlen($a) + \\strlen($b)'), $verified];
        yield 'concatenation may not lengthen' => [self::fn('string $a, string $b', 'bool', 'return strlen($a . $b) > strlen($a);', '$result === true'), $disproved];
        yield 'concatenation is not commutative' => [self::fn('string $a, string $b', 'string', 'return $a . $b;', '$result === $b . $a'), $disproved];
        yield 'length counts bytes of UTF-8' => [self::fn('int $x', 'int', 'return strlen("é");', '$result === 2'), $verified];
        yield 'length of escaped bytes' => [self::fn('int $x', 'int', 'return strlen("\\0\\xff\\"\\\\");', '$result === 4'), $verified];
        yield 'length is never negative' => [self::fn('string $s', 'int', 'return strlen($s);', '$result >= 0'), $verified];
        yield 'concatenating a negative int' => [self::fn('int $x', 'string', 'return "n=" . -5;', '$result === "n=-5"'), $verified];
        yield 'concatenating zero' => [self::fn('int $x', 'string', 'return 0 . "";', '$result === "0"'), $verified];
        yield 'concatenating an int parameter' => [self::fn('int $x', 'bool', 'return strlen("" . $x) >= 1;', '$result === true'), $verified];
        yield 'concatenating Booleans' => [self::fn('int $x', 'string', 'return true . "|" . false;', '$result === "1|"'), $verified];
        yield 'concatenating null' => [self::fn('?string $s', 'string', 'return $s . "";', '$s !== null || $result === ""'), $verified];
        yield 'compound concatenation' => [self::fn('string $s', 'string', '$s .= "!"; return $s;', '\\strlen($result) === \\strlen($s) + 1'), $verified];
        yield 'compound concatenation changes an int to a string' => [self::fn('int $x', 'string', '$x .= ""; return $x;', '\\strlen($result) >= 1'), $verified];
        yield 'offset of a literal' => [self::fn('int $x', 'string', 'return "abc"[1];', '$result === "b"'), $verified];
        yield 'negative offset of a literal' => [self::fn('int $x', 'string', 'return "abc"[-1];', '$result === "c"'), $verified];
        yield 'offset past the end is unknown' => [self::fn('int $x', 'string', 'return "abc"[3];', 'true'), $unknown];
        yield 'negative offset before the start is unknown' => [self::fn('int $x', 'string', 'return "abc"[-4];', 'true'), $unknown];
        yield 'offset of a parameter within bounds' => [self::fn('string $s', 'string', 'return $s[0];', '\\strlen($result) === 1', '\\strlen($s) > 0'), $verified];
        yield 'offset of a possibly empty parameter is unknown' => [self::fn('string $s', 'string', 'return $s[0];', 'true'), $unknown];
        yield 'last byte' => [self::fn('string $s', 'string', 'return $s[-1];', '$result === $s[\\strlen($s) - 1]', '\\strlen($s) > 0'), $verified];
        yield 'byte offsets of UTF-8' => [self::fn('int $x', 'string', 'return "é"[0];', '$result === "\\xc3"'), $verified];
        yield 'empty string is empty' => [self::fn('string $s', 'bool', 'return empty($s);', '$result === ($s === "" || $s === "0")'), $verified];
        yield 'zero string is falsy' => [self::fn('int $x', 'bool', '$s = "0"; return empty($s);', '$result === true'), $verified];
        yield 'str_contains' => [self::fn('string $s', 'bool', 'return str_contains("abc" . $s, "bc");', '$result === true'), $verified];
        yield 'str_contains of the empty needle' => [self::fn('string $s', 'bool', 'return str_contains($s, "");', '$result === true'), $verified];
        yield 'str_starts_with' => [self::fn('string $s', 'bool', 'return str_starts_with("ab" . $s, "a");', '$result === true'), $verified];
        yield 'str_ends_with' => [self::fn('string $s', 'bool', 'return str_ends_with($s . "yz", "z");', '$result === true'), $verified];
        yield 'str_ends_with is not str_contains' => [self::fn('int $x', 'bool', 'return str_ends_with("za", "z");', '$result === false'), $verified];
        yield 'str_ends_with may fail' => [self::fn('string $s', 'bool', 'return str_ends_with($s, "z");', '$result === true'), $disproved];
        yield 'nullable string coalesced' => [self::fn('?string $s', 'string', 'return $s ?? "none";', '$s !== null || $result === "none"'), $verified];
        yield 'building a string in a loop' => [self::fn('int $n', 'string', <<<'PHP'
            $s = ""; $i = 0;
            /** @invariant $i >= 0 && $i <= $n && \strlen($s) === $i @variant $n - $i */
            while ($i < $n) { $s .= "x"; $i++; }
            return $s;
            PHP, '\\strlen($result) === $n', '$n >= 0 && $n <= 100'), $verified];
        yield 'string comparison is unknown' => [self::fn('string $a, string $b', 'bool', 'return $a < $b;', 'true'), $unknown];
        yield 'loose string equality is unknown' => [self::fn('string $a, string $b', 'bool', 'return $a == $b;', 'true'), $unknown];
        yield 'interpolation is unknown' => [self::fn('string $a', 'string', 'return "x{$a}";', 'true'), $unknown];
        yield 'multibyte functions are unknown' => [self::fn('string $a', 'int', 'return mb_strlen($a);', 'true'), $unknown];
        yield 'offset writes are unknown' => [self::fn('string $a', 'string', '$a[0] = "x"; return $a;', 'true'), $unknown];
        yield 'offset of an int is unknown' => [self::fn('int $x', 'int', 'return $x[0];', 'true'), $unknown, 'Unsupported offset read of Int.'];
        yield 'string offset by a string is unknown' => [self::fn('string $s', 'string', 'return $s["0"];', 'true'), $unknown, 'Expected Int, got String.'];
        yield 'strlen of an int is unknown' => [self::fn('int $x', 'int', 'return strlen($x);', 'true'), $unknown, 'Expected String, got Int.'];
        yield 'string where an int is required is unknown' => [self::fn('string $s', 'int', 'return $s + 1;', 'true'), $unknown];
    }

    /**
     * @param list<string> $inputs Arguments to try.
     */
    #[DataProvider('phpCases')]
    public function testModelAgreesWithPhp(string $body, array $inputs): void
    {
        // Fixed test bodies, mirroring PhpExecutionComparisonTest: PHP executes the same function the model verifies.
        $function = eval("return static function (string \$s): string { {$body} };");
        $outputs = array_map(static fn (string $input): string => $function($input), $inputs);
        $ensures = implode(' || ', array_map(
            static fn (string $input, string $output): string => '($s === ' . self::literal($input) . ' && $result === ' . self::literal($output) . ')',
            $inputs,
            $outputs,
        ));
        $requires = implode(' || ', array_map(static fn (string $input): string => '$s === ' . self::literal($input), $inputs));

        self::assertSame(VerificationStatus::Verified, $this->verify(self::fn('string $s', 'string', $body, $ensures, $requires))->status);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function phpCases(): iterable
    {
        $inputs = ['', '0', 'a', 'é', "\xff\x00", 'abc'];

        yield 'concatenation with ints' => ['return $s . -12 . 0 . $s;', $inputs];
        yield 'first and last byte' => ['if (strlen($s) === 0) { return "-"; } return $s[0] . $s[-1];', $inputs];
        yield 'emptiness' => ['if (empty($s)) { return "empty"; } return "full";', $inputs];
        yield 'predicates' => ['$r = ""; if (str_contains($s, "b")) { $r .= "c"; } if (str_starts_with($s, "\xc3")) { $r .= "s"; } if (str_ends_with($s, "\x00")) { $r .= "e"; } return $r;', $inputs];
        yield 'length' => ['return "" . strlen($s . $s);', $inputs];
    }

    /**
     * Writes a string as a double-quoted PHP literal of hexadecimal escapes, safe inside a single-quoted contract.
     */
    private static function literal(string $bytes): string
    {
        return '"' . implode('', array_map(static fn (string $byte): string => sprintf('\\x%02x', ord($byte)), $bytes === '' ? [] : str_split($bytes))) . '"';
    }

    private static function fn(string $parameters, string $return, string $body, string $ensures, ?string $requires = null): string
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
