<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\VerificationStatus;

require_once __DIR__ . '/ProjectTestCase.php';

/**
 * Names, backing values, `from()`, `tryFrom()`, `cases()` and the methods and interfaces of enums.
 */
final class EnumOperationTest extends ProjectTestCase
{
    private const string ENUMS = <<<'PHP'
        enum Suit
        {
            case Hearts; case Spades; case Clubs;
            const Suit Lowest = self::Clubs;
        }
        enum Rank: int { case Low = 1; case Mid = 5; case High = -3; }
        enum Status: string { case Open = 'open'; case Done = "d\0\xC3\xA9"; case None = ''; }
        enum Nothing: int {}
        PHP;

    #[DataProvider('comparisons')]
    public function testMatchesPhp(string $type, string $returns, string $body, ?array $inputs = null, string $doc = ''): void
    {
        $namespace = __NAMESPACE__ . '\ObservedOperations';
        if (!enum_exists("{$namespace}\\Status")) {
            eval("namespace {$namespace}; " . self::ENUMS);
        }

        $this->assertBehavesLikePhp($namespace, self::ENUMS, $type, $returns, $body, $inputs ?? [...("{$namespace}\\{$type}")::cases()], $doc);
    }

    /**
     * @return iterable<string, array{string, string, string, 3?: list<mixed>|null, 4?: string}>
     */
    public static function comparisons(): iterable
    {
        $list = '/** @return list<\\' . __NAMESPACE__ . '\ObservedOperations\Suit> */';
        $ranks = [-3, -2, 0, 1, 2, 5, 6, PHP_INT_MIN, PHP_INT_MAX];
        $statuses = ['open', 'Open', '', "d\0\xC3\xA9", "d\0", ' open'];

        yield 'name of a unit case' => ['Suit', 'string', 'return $x->name;'];
        yield 'name of a backed case' => ['Rank', 'string', 'return $x->name;'];
        yield 'integer value' => ['Rank', 'int', 'return $x->value;'];
        yield 'string value' => ['Status', 'string', 'return $x->value . ":" . $x->name;'];
        yield 'arithmetic on values' => ['Rank', 'int', 'return $x->value * 2 + Rank::High->value;'];
        yield 'from an integer' => ['int', 'Rank', 'return Rank::from($x);', $ranks];
        yield 'from a string' => ['string', 'Status', 'return Status::from($x);', $statuses];
        yield 'from caught' => ['int', 'int', 'try { return Rank::from($x)->value + 1; } catch (\ValueError) { return -100; }', $ranks];
        yield 'from in any case' => ['int', 'string', 'return rank::FROM($x)->name;', $ranks];
        yield 'tryFrom an integer' => ['int', 'string', 'return (Rank::tryFrom($x) ?? Rank::Low)->name;', $ranks];
        yield 'tryFrom a string' => ['string', 'bool', 'return Status::tryFrom($x) === null;', $statuses];
        yield 'tryFrom of the value is the case' => ['Rank', 'bool', 'return Rank::tryFrom($x->value) === $x && Rank::from($x->value) === $x;'];
        yield 'cases' => ['int', 'array', 'return Suit::cases();', [0], $list];
        yield 'cases extended' => ['Suit', 'array', '$a = Suit::cases(); $a[] = $x; return $a;', null, $list];
        yield 'number and order of cases' => ['int', 'string', 'return Suit::cases()[$x]->name;', [0, 1, 2]];
        yield 'cases counted' => ['int', 'int', 'return \count(Suit::cases()) + \count(Nothing::cases());', [0]];
        yield 'cases counted in a loop' => ['Rank', 'int', <<<'PHP'
            $n = 0;
            /** @invariant $n === \PHPVerify\position() */
            foreach (Rank::cases() as $case) { $n = $n + 1; }
            return $n;
            PHP];
    }

    #[DataProvider('cases')]
    public function testOperations(string $source, string $name, VerificationStatus $expected, string $message = ''): void
    {
        $result = $this->resultsOf(['a' => '<?php ' . self::ENUMS . "\n" . $source])[$name];

        self::assertSame($expected, $result->status, $result->message);
        self::assertStringContainsString($message, $result->message);
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function cases(): iterable
    {
        $verified = VerificationStatus::Verified;
        $disproved = VerificationStatus::Disproved;
        $unknown = VerificationStatus::Unknown;
        $function = static fn (string $contract, string $signature, string $body, string $throws = ''): string => "{$throws} #[\\PHPVerify\\Ensures(" . self::quoted($contract) . ")] function f{$signature} { {$body} }";
        $throws = static fn (string $when): string => '#[\PHPVerify\Throws(\ValueError::class, ensures: ' . self::quoted($when) . ')]';

        yield 'from throws when no case has the value' => [$function('$result->value === $v', '(int $v): Rank', 'return Rank::from($v);', $throws('\Rank::tryFrom($v) === null')), 'f', $verified];
        yield 'from may throw' => [$function('true', '(int $v): Rank', 'return Rank::from($v);'), 'f', $unknown, 'exception'];
        yield 'from throws only for missing values' => [$function('true', '(int $v): Rank', 'return Rank::from($v);', $throws('$v > 5')), 'f', $disproved];
        yield 'from of an established value does not throw' => ['#[\PHPVerify\Requires(\'$v === 1 || $v === 5\')]' . $function('$result !== \Rank::High', '(int $v): Rank', 'return Rank::from($v);'), 'f', $verified];
        yield 'from is not a contract expression' => [$function('$result === \Rank::from($v)', '(int $v): ?Rank', 'return Rank::tryFrom($v);'), 'f', $unknown, 'call'];
        yield 'from with a value PHP converts' => [$function('true', '(string $v): Rank', 'return Rank::from($v);', $throws('true')), 'f', $unknown, 'Expected Int, got String'];
        yield 'tryFrom with a value PHP converts' => [$function('true', '(int $v): ?Status', 'return Status::tryFrom($v);'), 'f', $unknown, 'Expected String, got Int'];
        yield 'tryFrom with a nullable value' => [$function('true', '(?int $v): ?Rank', 'return Rank::tryFrom($v);'), 'f', $unknown, 'got ?Int'];
        yield 'from with a named argument' => [$function('true', '(int $v): Rank', 'return Rank::from(value: $v);', $throws('true')), 'f', $unknown];
        yield 'from without an argument' => [$function('true', '(): Rank', 'return Rank::from();', $throws('true')), 'f', $unknown, 'exactly one plain argument'];
        yield 'from of a unit enum' => [$function('true', '(int $v): Suit', 'return Suit::from($v);', $throws('true')), 'f', $unknown, 'Unsupported call'];
        yield 'tryFrom of a unit enum' => [$function('true', '(int $v): ?Suit', 'return Suit::tryFrom($v);'), 'f', $unknown, 'Unsupported call'];
        yield 'cases with an argument' => [$function('true', '(): int', 'return \count(Suit::cases(1));'), 'f', $unknown, 'Unsupported call'];
        yield 'from of an enum without cases always throws' => [$function('false', '(int $v): int', 'Nothing::from($v); return 1;', $throws('true')), 'f', $verified];
        yield 'value in a contract' => [$function('$result === $r->value', '(Rank $r): int', 'return match ($r) { Rank::Low => 1, Rank::Mid => 5, Rank::High => -3 };'), 'f', $verified];
        yield 'wrong value' => [$function('$result > 0', '(Rank $r): int', 'return $r->value;'), 'f', $disproved];
        yield 'value of a unit case' => [$function('true', '(Suit $s): int', 'return $s->value;'), 'f', $unknown, 'property Suit::$value'];
        yield 'undeclared property' => [$function('true', '(Suit $s): int', 'return $s->size;'), 'f', $unknown, 'property Suit::$size'];
        yield 'name in another case' => [$function('true', '(Suit $s): string', 'return $s->Name;'), 'f', $unknown, 'property Suit::$Name'];
        yield 'value of a nullable case' => [$function('true', '(?Rank $r): int', 'return $r->value;'), 'f', $unknown];
        yield 'value of a nullable case that is not null' => ['#[\PHPVerify\Requires(\'$r !== null\')]' . $function('$result === $r->value', '(?Rank $r): int', 'return $r->value;'), 'f', $verified];
        yield 'write to a case' => [$function('true', '(Suit $s): int', '$s->name = "x"; return 1;'), 'f', $unknown];
        yield 'constant that is not a case' => [$function('true', '(): Suit', 'return Suit::Lowest;'), 'f', $unknown, 'not a case'];
        yield 'documented lists need the fully qualified name' => ['/** @param list<Suit> $l */' . $function('true', '(array $l): int', 'return 1;'), 'f', $unknown, 'PHPDoc type'];
        yield 'elements of a list are cases' => ['/** @param non-empty-list<\Suit> $l */' . $function('$result > 0', '(array $l): int', 'return match ($l[0]) { Suit::Hearts => 1, Suit::Spades => 2, Suit::Clubs => 3 };'), 'f', $verified];
        yield 'elements of a list of nullable cases' => ['/** @param non-empty-list<?\Suit> $l */' . $function('$result > 0', '(array $l): int', 'return match ($l[0]) { Suit::Hearts => 1, Suit::Spades => 2, Suit::Clubs => 3 };'), 'f', $unknown];
    }

    #[DataProvider('methods')]
    public function testMethods(string $members, string $rest, string $name, VerificationStatus $expected, string $message = ''): void
    {
        $result = $this->resultsOf(['a' => "<?php namespace App; interface Priced { #[\\PHPVerify\\Ensures('\$result >= 0')] public function price(int \$n): int; } enum Size: int implements Priced { case S = 1; case L = 3; {$members} } {$rest}"])["App\\{$name}"];

        self::assertSame($expected, $result->status, $result->message);
        self::assertStringContainsString($message, $result->message);
    }

    /**
     * @return iterable<string, array{string, string, string, VerificationStatus, 4?: string}>
     */
    public static function methods(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;
        $price = static fn (string $body, string $ensures = '$result >= 0'): string => "#[\\PHPVerify\\Ensures('{$ensures}')] public function price(int \$n): int { {$body} }";
        $next = '#[\PHPVerify\Ensures(\'$result !== $this\')] public function next(): self { return match ($this) { self::S => self::L, static::L => Size::S }; }';
        $of = '#[\PHPVerify\Ensures(\'$result->value === ($big ? 3 : 1)\')] public static function of(bool $big): static { return self::from($big ? 3 : 1); }';
        $caller = static fn (string $ensures, string $signature, string $body): string => "#[\\PHPVerify\\Ensures('{$ensures}')] function f{$signature} { {$body} }";

        yield 'method on every case' => [$price('return $this->value;', '$result === $this->value'), '', 'Size::price', $verified];
        yield 'method wrong for one case' => [$price('return $this->value - 2;'), '', 'Size::price', $unknown, 'contract compatibility'];
        yield 'contract weaker than the interface\'s' => [$price('return $this === self::S ? 0 : $n;', 'true'), '', 'Size::price', $unknown, 'contract compatibility'];
        yield 'interface contract met without repeating it' => [$price('return $this->value;', 'true'), '', 'Size::price', $verified];
        yield 'method returning self' => [$next, '', 'Size::next', $verified];
        yield 'static method' => [$of, '', 'Size::of', $verified];
        yield 'self in a contract' => ['#[\PHPVerify\Ensures(\'$result === self::S\')] public static function least(): self { return self::S; }', '', 'Size::least', $unknown, 'relative class name'];
        yield 'method called on a parameter' => [$next, $caller('$result === ($s === \App\Size::S ? \App\Size::L : \App\Size::S)', '(Size $s): Size', 'return $s->next();'), 'f', $verified];
        yield 'method called on a case' => [$next, $caller('$result === \App\Size::L', '(): Size', 'return Size::S->next();'), 'f', $verified];
        yield 'callee declared after its caller' => ['#[\PHPVerify\Ensures(\'$result === $this\')] public function twice(): self { return $this->next()->next(); }' . $next, '', 'Size::twice', $verified];
        yield 'static method called' => [$of, $caller('$result === \App\Size::L', '(): Size', 'return Size::of(true);'), 'f', $verified];
        yield 'method called on a nullable value' => [$next, $caller('true', '(?Size $s): Size', 'return $s->next();'), 'f', $unknown, 'precondition'];
        yield 'method without a contract' => ['public function plain(): int { return 1; }', $caller('true', '(Size $s): int', 'return $s->plain();'), 'f', $unknown, 'no contract'];
        yield 'private method' => ['#[\PHPVerify\Ensures(\'$result === 1\')] private function hidden(): int { return 1; }', $caller('true', '(Size $s): int', 'return $s->hidden();'), 'f', $unknown, 'accessible'];
        yield 'static method called on a case' => [$of, $caller('true', '(Size $s): Size', 'return $s->of(true);'), 'f', $unknown, 'accessible instance method'];
        yield 'undeclared method' => ['', $caller('true', '(Size $s): int', 'return $s->other();'), 'f', $unknown, 'accessible instance method'];
        yield 'self in a class stays unsupported' => ['', 'final class Box { #[\PHPVerify\Ensures(\'true\')] public function same(): self { return $this; } }', 'Box::same', $unknown, 'relative class name self'];
        yield 'invariant over the value of a case' => ['', '#[\PHPVerify\Invariant(\'$this->count >= $this->size->value\')] final class Box { #[\PHPVerify\Requires(\'$count >= $size->value\')] #[\PHPVerify\Ensures(\'$this->count === $count\')] public function __construct(private int $count, private Size $size) {} #[\PHPVerify\Ensures(\'$result > 0\')] public function count(): int { return $this->count; } }', 'Box::count', $verified];
        yield 'invariant broken' => ['', '#[\PHPVerify\Invariant(\'$this->count >= $this->size->value\')] final class Box { #[\PHPVerify\Ensures(\'$this->count === $count\')] public function __construct(private int $count, private Size $size) {} }', 'Box::__construct', $unknown, 'invariant'];
    }

    public function testUnitEnumsMayDeclareTheirOwnConversions(): void
    {
        $source = '<?php enum Side { case Left; case Right; #[\PHPVerify\Ensures(\'$result === ($n < 0 ? \Side::Left : \Side::Right)\')] public static function from(int $n): self { return $n < 0 ? self::Left : self::Right; } #[\PHPVerify\Ensures(\'$result === \Side::Left\')] public static function tryFrom(): self { return self::Left; } }'
            . '#[\PHPVerify\Ensures(\'$result === \Side::Right\')] function f(): Side { return Side::from(4); } #[\PHPVerify\Ensures(\'$result === \Side::Left\')] function g(): Side { return Side::tryFrom(); }';
        $results = $this->resultsOf(['a' => $source]);

        self::assertSame(VerificationStatus::Verified, $results['f']->status, $results['f']->message);
        self::assertSame(VerificationStatus::Verified, $results['g']->status, $results['g']->message);
    }
}
