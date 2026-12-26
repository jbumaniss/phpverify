<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Compiler\ContractExpressionCompiler;
use PHPVerify\Analysis\Semantics\MathematicalIntegerSemantics;
use PHPVerify\FunctionVerifier;
use PHPVerify\Project\Data\SourceFileData;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Enum cases as finite, distinct types: identity, nullability, exhaustive matches and declarations across files.
 */
final class EnumTest extends TestCase
{
    private const string ENUMS = <<<'PHP'
        enum Suit { case Hearts; case Spades; case Clubs; }
        enum Rank: int { case Low = 1; case Mid = 1 + 4; case High = -3; }
        enum Status: string { case Open = 'open'; case Done = 'do' . 'ne'; }
        enum Single { case Only; }
        enum Nothing {}
        PHP;

    #[DataProvider('cases')]
    public function testEnums(string $contracts, string $signature, string $body, VerificationStatus $expected, ?string $message = null): void
    {
        $result = $this->resultsOf(['a' => '<?php namespace App; ' . self::ENUMS . " {$contracts} function subject{$signature} { {$body} }"])['App\subject'];

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * @return iterable<string, array{string, string, string, VerificationStatus, 4?: string}>
     */
    public static function cases(): iterable
    {
        $verified = VerificationStatus::Verified;
        $disproved = VerificationStatus::Disproved;
        $unknown = VerificationStatus::Unknown;
        $ensures = static fn (string $contract): string => "#[\\PHPVerify\\Ensures('{$contract}')]";
        $requires = static fn (string $contract): string => "#[\\PHPVerify\\Requires('{$contract}')]";

        yield 'returns its parameter' => [$ensures('$result === $s'), '(Suit $s): Suit', 'return $s;', $verified];
        yield 'returns a case' => [$ensures('$result === \App\Suit::Spades'), '(): Suit', 'return Suit::Spades;', $verified];
        yield 'returns another case' => [$ensures('$result === \App\Suit::Spades'), '(): Suit', 'return Suit::Hearts;', $disproved];
        yield 'a value is one of the cases' => [$ensures('$result'), '(Suit $s): bool', 'return $s === Suit::Hearts || $s === Suit::Spades || $s === Suit::Clubs;', $verified];
        yield 'every case is possible' => [$ensures('$result'), '(Suit $s): bool', 'return $s === Suit::Hearts || $s === Suit::Spades;', $disproved];
        yield 'an enum of one case has one value' => [$ensures('$result === \App\Single::Only'), '(Single $s): Single', 'return $s;', $verified];
        yield 'an enum without cases has no value' => [$ensures('true'), '(Nothing $n): int', 'return 1;', $unknown, 'Preconditions are unsatisfiable'];
        yield 'a nullable enum without cases is null' => [$ensures('$result === null'), '(?Nothing $n): ?Nothing', 'return $n;', $verified];
        yield 'a result is one of the cases' => [$ensures('$result !== \App\Suit::Hearts || $s === \App\Suit::Clubs'), '(Suit $s): Suit', 'if ($s === Suit::Clubs) { return Suit::Hearts; } return $s === Suit::Hearts ? Suit::Spades : $s;', $verified];

        yield 'exhaustive match' => [$ensures('$result >= 1 && $result <= 3'), '(Suit $s): int', 'return match ($s) { Suit::Hearts => 1, Suit::Spades => 2, Suit::Clubs => 3 };', $verified];
        yield 'match missing a case' => [$ensures('true'), '(Suit $s): int', 'return match ($s) { Suit::Hearts => 1, Suit::Spades => 2 };', $unknown, 'exception'];
        yield 'match missing a case excluded by the precondition' => [$requires('$s !== \App\Suit::Clubs') . $ensures('$result < 3'), '(Suit $s): int', 'return match ($s) { Suit::Hearts => 1, Suit::Spades => 2 };', $verified];
        yield 'unhandled case is a declared exception' => ['#[\PHPVerify\Throws(\UnhandledMatchError::class, ensures: \'$s === \App\Suit::Clubs\')]' . $ensures('$s !== \App\Suit::Clubs'), '(Suit $s): int', 'return match ($s) { Suit::Hearts => 1, Suit::Spades => 2 };', $verified];
        yield 'match on a nullable enum needs null' => [$ensures('true'), '(?Suit $s): int', 'return match ($s) { Suit::Hearts => 1, Suit::Spades => 2, Suit::Clubs => 3 };', $unknown, 'exception'];
        yield 'match on a nullable enum with null' => [$ensures('($result === 0) === ($s === null)'), '(?Suit $s): int', 'return match ($s) { null => 0, Suit::Hearts => 1, Suit::Spades => 2, Suit::Clubs => 3 };', $verified];
        yield 'match with grouped arms' => [$ensures('$result === ($s === \App\Suit::Hearts)'), '(Suit $s): bool', 'return match ($s) { Suit::Hearts => true, Suit::Spades, Suit::Clubs => false };', $verified];
        yield 'exhaustive switch' => [$ensures('$result > 0'), '(Suit $s): int', 'switch ($s) { case Suit::Hearts: return 1; case Suit::Spades: return 2; case Suit::Clubs: return 3; }', $verified];
        yield 'match compares cases of another enum' => [$ensures('$result === 2'), '(Suit $s): int', 'return match ($s) { Single::Only => 1, default => 2 };', $verified];

        yield 'cases of different enums are distinct' => [$ensures('$result === false'), '(Suit $s, Single $o): bool', 'return $s === $o;', $verified];
        yield 'a nullable case of another enum is distinct' => [$ensures('$result === false'), '(Suit $s, ?Single $o): bool', 'return $o === $s;', $verified];
        yield 'nullable values of different enums may both be null' => [$ensures('$result === false'), '(?Suit $s, ?Single $o): bool', 'return $o === $s;', $unknown];
        yield 'a case is not its position' => [$ensures('$result'), '(): bool', 'return Suit::Hearts === 0;', $unknown];
        yield 'an integer parameter does not accept a case' => [$ensures('true'), '(): int', 'return Rank::Low;', $unknown, 'Expected Int, got App\Rank'];
        yield 'a parameter of one enum does not accept another' => [$ensures('true'), '(Single $o): Suit', 'return $o;', $unknown, 'Expected App\Suit, got App\Single'];
        yield 'arithmetic is not defined' => [$ensures('true'), '(Rank $r): int', 'return $r + 1;', $unknown];
        yield 'ordering is not supported' => [$ensures('true'), '(Rank $r): bool', 'return $r < Rank::High;', $unknown];
        yield 'conversion to string is not supported' => [$ensures('true'), '(Status $s): string', 'return "a" . $s;', $unknown, 'to string'];

        yield 'null and cases' => [$ensures('$result === ($s ?? \App\Suit::Clubs)'), '(?Suit $s): Suit', 'return $s ?? Suit::Clubs;', $verified];
        yield 'nullable result' => [$ensures('$result === ($b ? \App\Suit::Hearts : null)'), '(bool $b): ?Suit', 'return $b ? Suit::Hearts : null;', $verified];
        yield 'nullable default null' => [$ensures('$result === $s'), '(?Suit $s = null): ?Suit', 'return $s;', $verified];
        yield 'default case' => [$ensures('$result === $s'), '(Suit $s = Suit::Spades): Suit', 'return $s;', $verified];
        yield 'default case of another enum' => [$ensures('true'), '(Suit $s = Single::Only): Suit', 'return $s;', $unknown, 'Expected App\Suit'];
        foreach (['$s == true', 'false == $s', '$s != $b'] as $comparison) {
            yield "loose comparison with a Boolean depends on how it is written: {$comparison}" => [$ensures('true'), '(Suit $s, bool $b): bool', "return {$comparison};", $unknown, 'loose comparison'];
        }
        yield 'a case is truthy' => [$ensures('$result === 1'), '(Suit $s): int', 'return $s ? 1 : 2;', $verified];
        yield 'backed cases' => [$ensures('$result === ($r === \App\Rank::High || $s === \App\Status::Done)'), '(Rank $r, Status $s): bool', 'return $r === Rank::High || $s === Status::Done;', $verified];
        yield 'arrays of cases' => [$ensures('$result === \App\Suit::Clubs'), '(): Suit', '$a = [Suit::Hearts, Suit::Clubs]; return $a[1];', $verified];

        yield 'case names are case-sensitive' => [$ensures('true'), '(): Suit', 'return Suit::hearts;', $unknown, 'not a case'];
        yield 'enum names are not' => [$ensures('$result === \app\suit::Hearts'), '(): SUIT', 'return suit::Hearts;', $verified];
        yield 'undeclared case' => [$ensures('true'), '(): Suit', 'return Suit::Stars;', $unknown, 'not a case'];
        yield 'undeclared enum' => [$ensures('true'), '(): int', 'return Other::Stars === Suit::Hearts ? 1 : 2;', $unknown, 'not a case'];
        yield 'class name constant' => [$ensures('true'), '(): string', 'return Suit::class;', $unknown, 'Expr_ClassConstFetch'];
        yield 'contracts need the fully qualified name' => [$ensures('$result === Suit::Hearts'), '(): Suit', 'return Suit::Hearts;', $unknown, 'fully qualified'];
        yield 'contracts reject relative names' => [$ensures('$result === self::Hearts'), '(): Suit', 'return Suit::Hearts;', $unknown, 'relative class name self'];
        yield 'enums cannot be created' => [$ensures('true'), '(): int', '$s = new Suit(); return 1;', $unknown];
    }

    #[DataProvider('declarations')]
    public function testDeclarations(string $enum, VerificationStatus $expected, string $message = ''): void
    {
        $result = $this->resultsOf(['a' => "<?php {$enum} #[\\PHPVerify\\Ensures('\$result === \\E::A')] function subject(): E { return E::A; }"])['subject'];

        self::assertSame($expected, $result->status, $result->message);
        self::assertStringContainsString($message, $result->message);
    }

    /**
     * @return iterable<string, array{string, VerificationStatus, 2?: string}>
     */
    public static function declarations(): iterable
    {
        $unknown = VerificationStatus::Unknown;

        yield 'constant expressions' => ['enum E: int { case A = 1 << 3; case B = 2 * 3 - 1; }', VerificationStatus::Verified];
        yield 'constants and methods beside the cases' => ['enum E { const D = self::A; case A; public function f(): int { return 1; } }', VerificationStatus::Verified];
        yield 'constant alias is not a case' => ['enum E { case B; const A = self::B; }', $unknown, 'not a case'];
        yield 'repeated value' => ['enum E: int { case A = 1; case B = 1; }', $unknown, 'repeats'];
        yield 'value of another type' => ['enum E: int { case A = "1"; }', $unknown, 'does not match'];
        yield 'overflowing value' => ['enum E: int { case A = PHP_INT_MAX; }', $unknown, 'constant expression'];
        yield 'missing value' => ['enum E: int { case A; }', $unknown, 'does not match'];
        yield 'value of a unit enum' => ['enum E { case A = 1; }', $unknown, 'does not match'];
        yield 'failing constant expression' => ['enum E: int { case A = 1 % 0; }', $unknown, 'constant expression'];
        yield 'constant from elsewhere' => ['enum E: int { case A = Other::B; }', $unknown, 'constant expression'];
        yield 'trait' => ['trait T {} enum E { use T; case A; }', $unknown, 'traits'];
        yield 'conditional declaration' => ['if (true) { enum E { case A; } }', $unknown, 'class type E'];
        yield 'declared twice' => ['enum E { case A; } enum E { case A; }', $unknown, 'more than once'];
    }

    public function testUnqualifiedNamesInContractsAreNotResolved(): void
    {
        $results = $this->resultsOf([
            'a' => '<?php enum Suit { case Hearts; case Spades; }',
            'b' => '<?php namespace App; enum Suit { case Spades; case Hearts; } #[\PHPVerify\Ensures(\'$s !== Suit::Hearts\')] function subject(\Suit $s): int { return 1; }',
        ]);

        self::assertSame(VerificationStatus::Unknown, $results['App\subject']->status);
        self::assertStringContainsString('fully qualified', $results['App\subject']->message);
    }

    public function testRelativeNamesInDefaultsAreNotResolved(): void
    {
        $results = $this->resultsOf(['a' => '<?php enum Suit { case Hearts; } final class Card { const X = 1; #[\PHPVerify\Ensures(\'$result === $n\')] public static function f(int $n = self::X): int { return $n; } }']);

        self::assertStringContainsString('relative class name self', $results['Card::f']->message);
    }

    public function testContractCompilersOfTheirOwnKnowTheEnums(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $functions = new FunctionVerifier($parser, $solver, contractCompiler: new ContractExpressionCompiler(new MathematicalIntegerSemantics()));
        $results = (new SourceVerifier($solver, $parser, $functions))->verify('<?php enum Suit { case Hearts; case Spades; } #[\PHPVerify\Ensures(\'$result === \Suit::Spades\')] function subject(): Suit { return Suit::Spades; }');

        self::assertSame(VerificationStatus::Verified, $results[0]->status, $results[0]->message);
    }

    /**
     * Requires the behaviour the running PHP version shows for every case to be verified and any deviation not to be.
     */
    #[DataProvider('comparisons')]
    public function testMatchesPhp(string $body, string $type = '?Status', string $returns = 'int'): void
    {
        $namespace = __NAMESPACE__ . '\ObservedEnum';
        if (!enum_exists("{$namespace}\\Status")) {
            eval("namespace {$namespace}; " . self::ENUMS);
        }
        $function = eval("namespace {$namespace}; return static function ({$type} \$x): {$returns} { {$body} };");
        $inputs = [...("{$namespace}\\" . ltrim($type, '?'))::cases(), ...(str_starts_with($type, '?') ? [null] : [])];
        $observed = array_map($function, $inputs);
        $contract = static fn (array $results): string => implode(' && ', array_map(
            static fn (mixed $input, mixed $result): string => '($x !== ' . var_export($input, true) . ' || $result === ' . var_export($result, true) . ')',
            $inputs,
            $results,
        ));
        $source = "<?php namespace {$namespace}; " . self::ENUMS;
        foreach ([$observed, ...array_map(static fn (int $index): array => array_replace($observed, [$index => $observed[$index] + 1]), array_keys($inputs))] as $index => $results) {
            $source .= " #[\\PHPVerify\\Ensures('{$contract($results)}')] function f{$index}({$type} \$x): {$returns} { {$body} }";
        }

        $results = array_values($this->resultsOf(['a' => $source]));
        self::assertSame(VerificationStatus::Verified, $results[0]->status, $results[0]->message . json_encode($observed));
        foreach (array_slice($results, 1) as $wrong) {
            self::assertSame(VerificationStatus::Disproved, $wrong->status, $wrong->message);
        }
    }

    /**
     * @return iterable<string, array{0: string, 1?: string}>
     */
    public static function comparisons(): iterable
    {
        foreach (['===', '!==', '==', '!='] as $operator) {
            foreach (['Status::Open', 'null'] as $operand) {
                yield "{$operator} {$operand}" => ["return \$x {$operator} {$operand} ? 1 : 2;"];
            }
        }
        foreach (['0', '1', "'open'", '[]', 'Single::Only', 'Status::Done'] as $operand) {
            yield "== {$operand}" => ["return \$x == {$operand} ? 1 : 2;"];
            yield "{$operand} ==" => ["return {$operand} == \$x ? 1 : 2;", 'Status'];
        }
        yield 'truth' => ['return ($x ? 1 : 0) + (empty($x) ? 100 : 0) + (isset($x) ? 1000 : 0);'];
        yield 'short ternary and coalescing' => ['$a = $x ?: Status::Done; $b = $x ?? Status::Open; return ($a === Status::Done ? 1 : 0) + ($b === Status::Open ? 10 : 0);'];
        yield 'switch' => ['switch ($x) { case Status::Open: return 1; case Status::Done: return 2; case null: return 3; default: return 4; }'];
        yield 'match' => ['return match ($x) { Status::Done => 2, null => 3, Status::Open => 4 };'];
        yield 'match true' => ['return match (true) { $x === Status::Done => 2, default => 3 };'];
        yield 'backed by int' => ['return match ($x) { Rank::High => 2, Rank::Low, Rank::Mid => 3 };', 'Rank'];
    }

    public function testPropertiesHoldCases(): void
    {
        $results = $this->resultsOf(['a' => '<?php ' . self::ENUMS . <<<'PHP'
            final class Card
            {
                private ?Suit $previous = null;
                private Suit $next = Suit::Clubs;
                #[\PHPVerify\Ensures('$this->suit === $suit && $this->previous === null && $this->next === \Suit::Clubs')]
                public function __construct(private Suit $suit) {}
                #[\PHPVerify\Modifies('$this')]
                #[\PHPVerify\Ensures('$this->suit === $suit && $this->previous === \PHPVerify\old($this->suit)')]
                public function change(Suit $suit): void { $this->previous = $this->suit; $this->suit = $suit; }
                #[\PHPVerify\Ensures('$result === 1 || $result === 2')]
                public function colour(): int { return match ($this->suit) { Suit::Hearts => 1, Suit::Spades, Suit::Clubs => 2 }; }
                #[\PHPVerify\Ensures('$result === \Suit::Hearts')]
                public function wrong(): Suit { return $this->suit; }
            }
            #[\PHPVerify\Ensures('$result === \Suit::Hearts')]
            function changed(): ?Suit { $card = new Card(Suit::Hearts); $card->change(Suit::Spades); return $card->previous(); }
            #[\PHPVerify\Ensures('$result === $suit')]
            function same(Suit $suit = Suit::Spades): Suit { return $suit; }
            #[\PHPVerify\Ensures('$result === \Suit::Spades')]
            function defaulted(): Suit { return same(); }
            #[\PHPVerify\Ensures('$result === 1')]
            function exhaustiveOnResult(Suit $s): int { return match (same($s)) { Suit::Hearts, Suit::Spades, Suit::Clubs => 1 }; }
            PHP]);
        $statuses = array_map(static fn (VerificationResult $result): VerificationStatus => $result->status, $results);

        self::assertSame(VerificationStatus::Verified, $statuses['Card::__construct'], $results['Card::__construct']->message);
        self::assertSame(VerificationStatus::Verified, $statuses['Card::change'], $results['Card::change']->message);
        self::assertSame(VerificationStatus::Verified, $statuses['Card::colour'], $results['Card::colour']->message);
        self::assertSame(VerificationStatus::Unknown, $statuses['Card::wrong']);
        self::assertSame(VerificationStatus::Unknown, $statuses['changed']);
        self::assertSame(VerificationStatus::Verified, $statuses['same']);
        self::assertSame(VerificationStatus::Verified, $statuses['defaulted'], $results['defaulted']->message);
        self::assertSame(VerificationStatus::Verified, $statuses['exhaustiveOnResult'], $results['exhaustiveOnResult']->message);
    }

    #[DataProvider('projects')]
    public function testEnumsAcrossFiles(array $files, VerificationStatus $expected, string $message = ''): void
    {
        $result = $this->resultsOf($files)['App\subject'];

        self::assertSame($expected, $result->status, $result->message);
        self::assertStringContainsString($message, $result->message);
    }

    /**
     * @return iterable<string, array{array<string, string>, VerificationStatus, 2?: string}>
     */
    public static function projects(): iterable
    {
        $enum = '<?php namespace Shop; enum Suit { case Hearts; case Spades; }';
        $subject = '<?php namespace App; use Shop\Suit as S; #[\PHPVerify\Ensures(\'$result === ($s === \Shop\Suit::Hearts ? 1 : 2)\')] function subject(S $s): int { return match ($s) { S::Hearts => 1, S::Spades => 2 }; }';
        $unknown = VerificationStatus::Unknown;

        yield 'declared in another file' => [['a' => $enum, 'b' => $subject], VerificationStatus::Verified];
        yield 'declared in a later file' => [['b' => $subject, 'a' => $enum], VerificationStatus::Verified];
        yield 'not analysed' => [['b' => $subject], $unknown, 'only final classes'];
        yield 'declared by two files' => [['a' => $enum, 'b' => $subject, 'c' => $enum], $unknown, 'more than once'];
        yield 'name reused by a class' => [['a' => $enum, 'b' => $subject, 'c' => '<?php namespace Shop; final class SUIT {}'], $unknown, 'more than once'];
        yield 'another file declares it conditionally' => [['a' => $enum, 'b' => $subject, 'c' => '<?php namespace Shop; if (true) { enum Suit { case Hearts; } }'], $unknown, 'more than once'];
        yield 'same name in another namespace' => [['a' => $enum, 'b' => $subject, 'c' => '<?php namespace Other; enum Suit { case Hearts; }'], VerificationStatus::Verified];
        yield 'callee default is evaluated in the callee\'s file' => [
            [
                'a' => $enum,
                'b' => '<?php namespace Lib; use Shop\Suit; #[\PHPVerify\Ensures(\'$result === $s\')] function pick(Suit $s = Suit::Spades): Suit { return $s; }',
                'c' => '<?php namespace App; use function Lib\pick; #[\PHPVerify\Ensures(\'$result === \Shop\Suit::Spades\')] function subject(): \Shop\Suit { return pick(); }',
            ],
            VerificationStatus::Verified,
        ];
    }

    /**
     * Verifies files together.
     *
     * @param array<string, string> $files Source by path.
     * @return array<string, VerificationResult> Results by qualified name.
     */
    private function resultsOf(array $files): array
    {
        $verifier = new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3'));
        $results = [];
        foreach ($verifier->verifyProject(array_map(static fn (string $path, string $source): SourceFileData => new SourceFileData($path, $source), array_keys($files), $files)) as $file) {
            self::assertNull($file->error);
            foreach ($file->results as $result) {
                $results[($result->class === null ? '' : $result->class . '::') . $result->name] = $result;
            }
        }

        return $results;
    }
}
