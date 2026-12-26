<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Generation\Value\ArrayValue;
use PHPVerify\Generation\Value\ScalarValue;

require_once __DIR__ . '/GeneratedTestsTestCase.php';

/**
 * Tests generated for arrays, and for objects created by verified constructors.
 */
final class StructuredInputTest extends GeneratedTestsTestCase
{
    private const string LINE = '#[Invariant(\'$this->quantity >= 1 && $this->quantity <= 100 && $this->price >= 0 && $this->price <= 1000\')] final readonly class Line { '
        . '#[Requires(\'$quantity >= 1 && $quantity <= 100 && $price >= 0 && $price <= 1000\')] #[Ensures(\'$this->quantity === $quantity && $this->price === $price\')] public function __construct(public int $quantity, private int $price) {} '
        . '#[Ensures(\'$result === $this->quantity * $this->price\')] public function total(): int { return $this->quantity * $this->price; } '
        . '#[Ensures(\'$result === ($this->quantity === $other->quantity)\')] public function sameQuantity(Line $other): bool { return $this->quantity === $other->quantity; } } ';

    /**
     * @param array<string, string> $deviations
     * @param array<string, string> $expected Some of the outcomes.
     */
    #[DataProvider('implementations')]
    public function testGeneratedTestsAcceptTheImplementationAndRejectDeviations(string $source, array $deviations, string $declaration, array $expected): void
    {
        $outcomes = self::outcomes($this->assertMeaningful($source, $deviations)[$declaration]);

        self::assertSame($expected, array_intersect_key($outcomes, $expected));
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string, array<string, string>}>
     */
    public static function implementations(): iterable
    {
        yield 'lists' => [
            '/** @param list<int> $xs */ #[Ensures(\'$result === \count($xs)\')] function size(array $xs): int { return \count($xs); } '
            . '/** @param list<int> $xs */ #[Ensures(\'\count($xs) > 0 && $result === $xs[0]\')] #[Throws(\UnderflowException::class, ensures: \'\count($xs) === 0\')] function first(array $xs): int { if (\count($xs) === 0) { throw new \UnderflowException(); } return $xs[0]; }',
            ['return \count($xs)' => 'return \count(array_unique($xs))', 'return $xs[0]' => 'return $xs[\count($xs) - 1]', 'throw new \UnderflowException()' => 'return 0'],
            'first',
            ['$xs = [3, 5]' => 'returns 3', '$xs = []' => 'throws \UnderflowException', '$xs = [5, 3]' => 'returns 5'],
        ];
        yield 'array results' => [
            '/** @return list<int> */ #[Ensures(\'$result === [$x, $y]\')] function pair(int $x, int $y): array { return [$x, $y]; } '
            . '/** @return array<string, ?string> */ #[Ensures(\'$result === ["name" => $n, "7x" => null]\')] function row(string $n): array { return ["name" => $n, "7x" => null]; } '
            . '/** @param list<int> $xs @return list<int> */ #[Ensures(\'$result === $xs\')] function copy_of(array $xs): array { return $xs; }',
            ['return [$x, $y]' => 'return [$y, $x]', 'return ["name" => $n, "7x" => null]' => 'return ["7x" => null, "name" => $n]', 'return $xs' => 'return \array_slice($xs, 0, 1)'],
            'row',
            ["\$n = 'abc'" => "returns ['name' => 'abc', '7x' => null]", "\$n = ''" => "returns ['name' => '', '7x' => null]"],
        ];
        yield 'arrays with string keys' => [
            '/** @param array<string, int> $xs */ #[Ensures(\'$result === ($xs["rate"] ?? 7)\')] function rate(array $xs): int { return $xs["rate"] ?? 7; }',
            ['return $xs["rate"] ?? 7' => 'return $xs["rates"] ?? 7', 'return $xs["rate"]' => 'return $xs["a"] ?? $xs["rate"]'],
            'rate',
            ["\$xs = ['a' => 3, 'b' => 5]" => 'returns 7', '$xs = []' => 'returns 7', "\$xs = ['rate' => 3]" => 'returns 3'],
        ];
        yield 'nullable lists of strings and enums' => [
            'enum E { case A; case B; } /** @param list<\E>|null $xs */ #[Ensures(\'$result === (\count($xs ?? []) > 1)\')] function many(?array $xs): bool { return \count($xs ?? []) > 1; } /** @param list<string> $xs */ #[Requires(\'\count($xs) > 1\')] #[Ensures(\'$result === $xs[1]\')] function second(array $xs): string { return $xs[1]; }',
            ['return \count($xs ?? []) > 1' => 'return \count($xs ?? []) > 0', 'return $xs[1]' => 'return $xs[0]'],
            'many',
            ['$xs = [\E::A, \E::B]' => 'returns true', '$xs = null' => 'returns false', '$xs = [\E::A]' => 'returns false'],
        ];
        yield 'objects of verified constructors' => [
            'namespace Shop; ' . self::LINE . '#[Ensures(\'$result === ($line->quantity > 10)\')] function bulk(Line $line): bool { return $line->quantity > 10; }',
            ['return $this->quantity * $this->price' => 'return $this->quantity + $this->price', 'return $this->quantity === $other' => 'return $this->quantity >= $other', 'return $line->quantity > 10' => 'return $line->quantity >= 10'],
            'Shop\bulk',
            ['$line = new \Shop\Line(3, 5)' => 'returns false', '$line = new \Shop\Line(10, 5)' => 'returns false', '$line = new \Shop\Line(11, 5)' => 'returns true'],
        ];
        yield 'exceptions of constructors, and nullable objects' => [
            'final readonly class Age { #[Ensures(\'$years >= 0 && $this->years === $years\')] #[Throws(\InvalidArgumentException::class, ensures: \'$years < 0\')] public function __construct(public int $years) { if ($years < 0) { throw new \InvalidArgumentException(); } } } #[Ensures(\'$result === $years\')] function years(int $years, ?Age $age): int { if ($age === null) { return $years; } return $years; }',
            ['if ($years < 0)' => 'if ($years < -1)', 'if ($age === null) { return $years; }' => 'if ($age === null) { return 0; }'],
            'Age::__construct',
            ['$years = -1' => 'throws \InvalidArgumentException'],
        ];
        yield 'separate objects are never identical, an object held twice is' => [
            'final readonly class P { #[Ensures(\'$this->x === $x\')] public function __construct(public int $x) {} } final readonly class Pair { public P $l; public P $r; #[Ensures(\'$this->l === $p && $this->r === $p\')] public function __construct(P $p) { $this->l = $p; $this->r = $p; } #[Ensures(\'$result === ($this->l === $this->r)\')] public function twin(): bool { return $this->l === $this->r; } } #[Ensures(\'$result === ($a === $b)\')] function same(P $a, P $b): bool { return $a === $b; }',
            ['return $a === $b' => 'return $a->x === $b->x', 'return $this->l === $this->r' => 'return $this->l !== $this->r'],
            'Pair::twin',
            ['$this = new \Pair(new \P(3))' => 'returns true'],
        ];
        yield 'the argument a property holds' => [
            'final readonly class P { #[Ensures(\'$this->x === $x\')] public function __construct(public int $x) {} } final readonly class Swap { public P $l; #[Ensures(\'$this->l === $b\')] public function __construct(P $a, P $b) { $this->l = $b; } #[Ensures(\'$result === $this->l->x\')] public function left(): int { return $this->l->x; } }',
            ['$this->l = $b' => '$this->l = $a', 'return $this->l->x' => 'return 5'],
            'Swap::left',
            ['$this = new \Swap(new \P(3), new \P(0))' => 'returns 0'],
        ];
        yield 'sizes and keys near literals' => [
            '/** @param list<int> $xs */ #[Ensures(\'$result === (\count($xs) >= 4)\')] function many(array $xs): bool { return \count($xs) >= 4; } /** @param array<string, int> $xs */ #[Ensures(\'$result === ($xs["net"] ?? $xs["gross"] ?? 0)\')] function amount(array $xs): int { return $xs["net"] ?? $xs["gross"] ?? 0; }',
            ['return \count($xs) >= 4' => 'return \count($xs) > 4', '?? $xs["gross"] ?? 0; }' => '?? 0; }'],
            'many',
            ['$xs = [3, 5, 7, 12]' => 'returns true', '$xs = [3, 5, 7]' => 'returns false'],
        ];
        yield 'nested objects, enums and lists as state' => [
            'namespace Deep; enum Unit { case Kg; case Lb; } final readonly class W { #[Ensures(\'$this->n === $n && $this->unit === $unit\')] public function __construct(public int $n, public Unit $unit) {} } '
            . 'final readonly class Box { /** @var list<int> */ private array $tags; /** @param list<int> $tags */ #[Ensures(\'$this->w === $w && $this->tags === $tags\')] public function __construct(private W $w, array $tags) { $this->tags = $tags; } '
            . '#[Ensures(\'$result === ($this->w->unit === \Deep\Unit::Kg && \count($this->tags) === 2)\')] public function plain(): bool { return $this->w->unit === Unit::Kg && \count($this->tags) === 2; } }',
            ['return $this->w->unit === Unit::Kg' => 'return $this->w->unit !== Unit::Kg', '\count($this->tags) === 2; }' => '\count($this->tags) > 2; }'],
            'Deep\Box::plain',
            ['$this = new \Deep\Box(new \Deep\W(3, \Deep\Unit::Lb), [5, 7])' => 'returns false', '$this = new \Deep\Box(new \Deep\W(3, \Deep\Unit::Kg), [5, 7])' => 'returns true'],
        ];
        yield 'methods changing their object' => [
            'final class Counter { private int $n; #[Requires(\'$n >= 0 && $n < 100\')] #[Ensures(\'$this->n === $n\')] public function __construct(int $n) { $this->n = $n; } #[Requires(\'$this->n < 1000\')] #[Modifies(\'$this\')] #[Ensures(\'$this->n === \PHPVerify\old($this->n) + 1 && $result === $this->n\')] public function next(): int { $this->n = $this->n + 1; return $this->n; } }',
            ['return $this->n' => 'return $this->n - 1'],
            'Counter::next',
            ['$this = new \Counter(3)' => 'returns 4', '$this = new \Counter(0)' => 'returns 1', '$this = new \Counter(99)' => 'returns 100'],
        ];
    }

    /**
     * @param list<string> $notes
     */
    #[DataProvider('unsupported')]
    public function testUnsupportedConstructionIsReported(string $source, array $notes, int $cases = 0): void
    {
        $plan = $this->plansOf($source)['f'];

        self::assertSame($notes, $plan->notes);
        self::assertCount($cases, $plan->cases);
    }

    /**
     * @return iterable<string, array{0: string, 1: list<string>, 2?: int}>
     */
    public static function unsupported(): iterable
    {
        $use = ' #[Ensures(\'$result === 1\')] function f(C $c): int { return 1; }';
        yield 'constructor without a contract' => ['final class C { public function __construct() {} }' . $use, ['No C object can be constructed: the class has no verified public constructor.']];
        yield 'no constructor' => ['final class C { public int $n = 0; }' . $use, ['No C object can be constructed: the class has no verified public constructor.']];
        yield 'private constructor' => ['final class C { #[Ensures(\'true\')] private function __construct() {} }' . $use, ['No C object can be constructed: the class has no verified public constructor.']];
        yield 'disproved constructor' => ['final class C { #[Ensures(\'$this->n === 2\')] public function __construct(public int $n) {} }' . $use, ['No C object can be constructed: the class has no verified public constructor.']];
        yield 'state from an internal object' => ['final class D { #[Ensures(\'true\')] public function __construct() {} } final class C { public D $d; #[Ensures(\'true\')] public function __construct() { $this->d = new D(); } }' . $use, ['No C object can be constructed: the value of property $d is not established.']];
        yield 'constructor needing its own class' => ['final class C { #[Ensures(\'true\')] public function __construct(public C $c) {} }' . $use, ['No C object can be constructed: No C object can be constructed: No C object can be constructed: No C object can be constructed: objects are nested more than 3 deep.']];
        yield 'null remains for nullable parameters' => ['final class C { public function __construct() {} } #[Ensures(\'$result === 1\')] function f(?C $c): int { return 1; }', ['No C object can be constructed: the class has no verified public constructor.'], 1];
        yield 'constructor calling a function that leaves the state open' => ['#[Ensures(\'$result > 0\')] function g(): int { return 1; } final class C { public int $n; #[Ensures(\'$this->n > 0\')] public function __construct() { $this->n = g(); } }' . $use, ['No C object can be constructed: the value of property $n is not established.']];
        yield 'constructor leaving the next key of an array open' => ['/** @return array<int, int> */ #[Ensures(\'\count($result) === 0\')] function blank(): array { $xs = []; $xs[20] = 1; unset($xs[20]); return $xs; } final class C { /** @var array<int, int> */ private array $xs; #[Ensures(\'\count($this->xs) === 0\')] public function __construct() { $this->xs = blank(); } }' . $use, ['No C object can be constructed: the value of property $xs is not established.']];
        yield 'constructor leaving the next key of a nested array open' => ['/** @return array<int, int> */ #[Ensures(\'\count($result) === 0\')] function blank(): array { $xs = []; $xs[20] = 1; unset($xs[20]); return $xs; } final class C { /** @var array<int, array<int, int>> */ private array $xs; #[Ensures(\'\count($this->xs) === 1\')] public function __construct() { $this->xs = [blank()]; } }' . $use, ['No C object can be constructed: the value of property $xs is not established.']];
        yield 'constructor that may throw' => ['#[Ensures(\'true\')] #[Throws(\LogicException::class)] function g(): int { return 1; } final class C { #[Ensures(\'true\')] #[Throws(\LogicException::class)] public function __construct() { g(); } }' . $use, ['No C object can be constructed: the constructor may throw.']];
        yield 'constructor changing an object it is given' => ['final class P { private int $x; #[Ensures(\'$this->x === $x\')] public function __construct(int $x) { $this->x = $x; } #[Modifies(\'$this\')] #[Ensures(\'$this->x === 7\')] public function seven(): void { $this->x = 7; } } final class C { private P $p; #[Modifies(\'$p\')] #[Ensures(\'$this->p === $p\')] public function __construct(P $p) { $p->seven(); $this->p = $p; } }' . $use, ['No C object can be constructed: the constructor may change an object it is given.']];
        yield 'constructor replacing an object held by one it is given with an equal one' => ['final class I { #[Ensures(\'$this->n === $n\')] public function __construct(private int $n) {} } final class O { #[Ensures(\'$this->i === $i\')] public function __construct(private I $i) {} #[Modifies(\'$this\')] #[Ensures(\'$this->i === $i\')] public function put(I $i): void { $this->i = $i; } } final readonly class C { #[Modifies(\'$o\')] #[Ensures(\'$this->o === $o && $this->i === $i\')] public function __construct(public O $o, public I $i) { $o->put($i); } }' . $use, ['No C object can be constructed: the constructor may change an object it is given.']];
        yield 'uninitialized property' => ['final class C { public int $n; #[Ensures(\'true\')] public function __construct() {} }' . $use, ['No C object can be constructed: the class has no verified public constructor.']];
    }

    public function testStatesOnlyMethodCallsReachAreNotInvented(): void
    {
        $plans = $this->plansOf('final class Door { private bool $open; #[Ensures(\'$this->open === false\')] public function __construct() { $this->open = false; } #[Modifies(\'$this\')] #[Ensures(\'$this->open === true\')] public function open(): void { $this->open = true; } #[Ensures(\'$this->open && $result === 1\')] #[Throws(\LogicException::class, ensures: \'!$this->open\')] public function enter(): int { if (!$this->open) { throw new \LogicException(); } return 1; } }');

        self::assertSame(['$this = new \Door()' => 'throws \LogicException'], self::outcomes($plans['Door::enter']));
        self::assertSame(['No input found for the return path 1.'], $plans['Door::enter']->notes);
        self::assertSame(['nothing is returned to compare'], self::reasons($plans['Door::open']));
    }

    public function testConstructorsAreNotCalledWithIdentitiesTheyDoNotAccept(): void
    {
        $plan = $this->plansOf('final readonly class P { #[Ensures(\'$this->x === $x\')] public function __construct(public int $x) {} } final readonly class C { public ?P $p; #[Requires(\'$a === $b\')] #[Ensures(\'$this->p === $a\')] public function __construct(P $a, P $b) { $this->p = $a; } #[Ensures(\'$result === ($this->p === null)\')] public function none(): bool { return $this->p === null; } }')['C::none'];

        self::assertSame([], $plan->cases);
        self::assertSame(['No C object can be constructed: the constructor does not accept the arguments.'], $plan->notes);
    }

    public function testPreconditionsAreNotMetByAnUnknownNextKey(): void
    {
        $plan = $this->plansOf('/** @return array<int, int> */ #[Ensures(\'\count($result) === 0\')] function blank(): array { $xs = []; $xs[20] = 1; unset($xs[20]); return $xs; } final class C { /** @var array<int, int> */ private array $xs; #[Ensures(\'\count($this->xs) === 0\')] public function __construct() { $this->xs = blank(); } #[Requires(\'\count($this->xs) === 0 && \PHPVerify\nextKey($this->xs) === 0\')] #[Ensures(\'$result === 1\')] public function fresh(): int { $xs = $this->xs; $xs[] = 5; return \array_key_exists(0, $xs) ? 1 : 2; } }')['C::fresh'];

        self::assertSame([], $plan->cases);
        self::assertSame(['No C object can be constructed: the value of property $xs is not established.'], $plan->notes);
    }

    public function testLargeAndObjectResultsAreNotCompared(): void
    {
        $plans = $this->plansOf('final readonly class P { #[Ensures(\'$this->x === $x\')] public function __construct(public int $x) {} } #[Ensures(\'$result->x === $x\')] function p(int $x): P { return new P($x); } /** @return list<int> */ #[Ensures(\'$result === [1, 2, 3]\')] function three(): array { return [1, 2, 3]; }', new GenerationLimitsPolicy(elements: 2));

        self::assertSame(['results of type P are not compared'], self::reasons($plans['p']));
        self::assertSame(['arrays of more than 2 elements are not compared'], self::reasons($plans['three']));
    }

    public function testStateNoCodeUsesIsStillComplete(): void
    {
        $plan = $this->plansOf('final readonly class P { #[Ensures(\'$this->x === $x\')] public function __construct(public int $x) {} } final readonly class Q { #[Ensures(\'$this->p === $p\')] public function __construct(public P $p) {} } final readonly class R { #[Ensures(\'$this->q === $q\')] public function __construct(public Q $q) {} } #[Ensures(\'$result === 1\')] function f(R $r): int { return 1; }')['f'];

        self::assertSame([], $plan->notes);
        self::assertSame('returns 1', self::outcomes($plan)['$r = new \R(new \Q(new \P(3)))']);
    }

    public function testAnArrayIsOneTermOnlyWhenEveryPartIsKnown(): void
    {
        $type = new ArrayType(new ArrayType(SortEnum::Int));
        $inner = [new ScalarValue(3)];

        self::assertNotNull(ArrayValue::literal([ArrayValue::literal($inner)])->term($type));
        self::assertNull(ArrayValue::literal([new ArrayValue($inner)])->term($type));
        self::assertNull((new ArrayValue([ArrayValue::literal($inner)]))->term($type));
        self::assertStringContainsString('3', ArrayValue::literal([new ArrayValue($inner)])->equals(new ExpressionData($type, 'a')));
    }

    public function testObjectsAreLimited(): void
    {
        $source = self::LINE . '#[Ensures(\'$result === 1\')] function f(Line $line): int { return 1; }';

        self::assertCount(3, $this->plansOf($source, new GenerationLimitsPolicy(objects: 3))['f']->cases);
    }
}
