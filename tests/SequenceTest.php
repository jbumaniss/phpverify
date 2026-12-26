<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\Generation\Data\SetupCallData;
use PHPVerify\Generation\Data\TestCaseData;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Generation\Value\ObjectValue;

require_once __DIR__ . '/GeneratedTestsTestCase.php';

/**
 * Tests generated for objects in states that sequences of verified method calls reach.
 */
final class SequenceTest extends GeneratedTestsTestCase
{
    private const string ORDER = <<<'PHP'
        namespace Shop;
        enum Status { case Open; case Confirmed; case Paid; case Cancelled; }
        final readonly class Item { #[Requires('$price > 0 && $price < 1000')] #[Ensures('$this->price === $price')] public function __construct(public int $price) {} }
        #[Invariant('$this->total >= 0 && $this->total <= 100000')]
        final class Order {
            private Status $status;
            private int $total;
            private ?Item $last;
            #[Ensures('$this->status === \Shop\Status::Open && $this->total === 0 && $this->last === null')]
            public function __construct() { $this->status = Status::Open; $this->total = 0; $this->last = null; }
            #[Requires('$this->total < 10000 && $item->price > 0 && $item->price < 1000')] #[Modifies('$this')]
            #[Ensures('\PHPVerify\old($this->status) === \Shop\Status::Open && $this->status === \Shop\Status::Open && $this->total === \PHPVerify\old($this->total) + $item->price && $this->last === $item')]
            #[Throws(\DomainException::class, ensures: '\PHPVerify\old($this->status) !== \Shop\Status::Open')]
            public function add(Item $item): void { if ($this->status !== Status::Open) { throw new \DomainException(); } $this->total = $this->total + $item->price; $this->last = $item; }
            #[Modifies('$this->status')]
            #[Ensures('\PHPVerify\old($this->status) === \Shop\Status::Open && $this->total > 0 && $this->status === \Shop\Status::Confirmed')]
            #[Throws(\DomainException::class, ensures: '\PHPVerify\old($this->status) !== \Shop\Status::Open || $this->total === 0')]
            public function confirm(): void { if ($this->status !== Status::Open || $this->total === 0) { throw new \DomainException(); } $this->status = Status::Confirmed; }
            #[Requires('$amount >= 0')] #[Modifies('$this->status')]
            #[Ensures('\PHPVerify\old($this->status) === \Shop\Status::Confirmed && $amount >= $this->total && $this->status === \Shop\Status::Paid && $result === $amount - $this->total')]
            #[Throws(\DomainException::class, ensures: '\PHPVerify\old($this->status) !== \Shop\Status::Confirmed')] #[Throws(\RangeException::class, ensures: '$amount < $this->total')]
            public function pay(int $amount): int { if ($this->status !== Status::Confirmed) { throw new \DomainException(); } if ($amount < $this->total) { throw new \RangeException(); } $this->status = Status::Paid; return $amount - $this->total; }
            #[Modifies('$this->status')]
            #[Ensures('$this->status === \Shop\Status::Cancelled && $result === (\PHPVerify\old($this->status) === \Shop\Status::Confirmed)')]
            #[Throws(\DomainException::class, ensures: '\PHPVerify\old($this->status) === \Shop\Status::Paid || \PHPVerify\old($this->status) === \Shop\Status::Cancelled')]
            public function cancel(): bool { $refund = $this->status === Status::Confirmed; if ($this->status === Status::Paid || $this->status === Status::Cancelled) { throw new \DomainException(); } $this->status = Status::Cancelled; return $refund; }
            #[Ensures('$result === ($this->last === null ? 0 : $this->last->price)')]
            public function lastPrice(): int { return $this->last === null ? 0 : $this->last->price; }
        }
        PHP;

    private const string POINT = 'final class P { private int $x; #[Ensures(\'$this->x === $x\')] public function __construct(int $x) { $this->x = $x; } #[Modifies(\'$this\')] #[Ensures(\'$this->x === 7\')] public function seven(): void { $this->x = 7; } #[Ensures(\'$result === $this->x\')] public function x(): int { return $this->x; } } ';

    private const string COUNTER = 'final class Counter { private int $n; #[Ensures(\'$this->n === 0\')] public function __construct() { $this->n = 0; } #[Requires(\'$this->n < 1000\')] #[Modifies(\'$this\')] #[Ensures(\'$this->n === \PHPVerify\old($this->n) + 1\')] public function up(): void { $this->n = $this->n + 1; } #[Ensures(\'$result === $this->n\')] public function n(): int { return $this->n; } }';

    /**
     * @param array<string, string> $deviations
     * @param array<string, array<string, string>> $expected Some of the outcomes by declaration.
     */
    #[DataProvider('implementations')]
    public function testGeneratedTestsAcceptTheImplementationAndRejectDeviations(string $source, array $deviations, array $expected): void
    {
        $plans = $this->assertMeaningful($source, $deviations);

        foreach ($expected as $declaration => $outcomes) {
            self::assertSame($outcomes, array_replace($outcomes, array_intersect_key(self::outcomes($plans[$declaration]), $outcomes)));
            self::assertSame([], array_diff_key($outcomes, self::outcomes($plans[$declaration])), $declaration);
        }
    }

    /**
     * @return iterable<string, array{string, array<string, string>, array<string, array<string, string>>}>
     */
    public static function implementations(): iterable
    {
        yield 'legal and illegal transitions of a workflow' => [
            self::ORDER,
            [
                '$this->total = $this->total + $item->price' => '$this->total = $item->price',
                '$this->status = Status::Confirmed' => '$this->status = Status::Paid',
                'if ($amount < $this->total)' => 'if ($amount <= $this->total)',
                '$this->status = Status::Paid; return' => 'return',
                '$this->last = $item' => '$this->last = new Item(1)',
                '|| $this->status === Status::Cancelled' => '',
            ],
            [
                'Shop\Order::pay' => [
                    '$amount = 3, $this = new \Shop\Order()' => 'throws \DomainException',
                    '$amount = 3, $this = new \Shop\Order()->add(new \Shop\Item(3))->confirm()' => 'returns 0',
                    '$amount = 1, $this = new \Shop\Order()->add(new \Shop\Item(3))->confirm()' => 'throws \RangeException',
                    '$amount = 3, $this = new \Shop\Order()->add(new \Shop\Item(3))->confirm()->pay(3)' => 'throws \DomainException',
                ],
                'Shop\Order::cancel' => [
                    '$this = new \Shop\Order()' => 'returns false',
                    '$this = new \Shop\Order()->add(new \Shop\Item(3))->confirm()' => 'returns true',
                    '$this = new \Shop\Order()->cancel()' => 'throws \DomainException',
                    '$this = new \Shop\Order()->add(new \Shop\Item(3))->confirm()->pay(3)' => 'throws \DomainException',
                ],
                'Shop\Order::lastPrice' => ['$this = new \Shop\Order()->add(new \Shop\Item(1))->add(new \Shop\Item(3))' => 'returns 3'],
            ],
        ];
        yield 'a state only method calls reach' => [
            'final class Door { private bool $open; #[Ensures(\'$this->open === false\')] public function __construct() { $this->open = false; } #[Modifies(\'$this\')] #[Ensures(\'$this->open === true\')] public function open(): void { $this->open = true; } #[Ensures(\'$this->open && $result === 1\')] #[Throws(\LogicException::class, ensures: \'!$this->open\')] public function enter(): int { if (!$this->open) { throw new \LogicException(); } return 1; } }',
            ['$this->open = true' => '$this->open = false', 'return 1' => 'return 2'],
            ['Door::enter' => ['$this = new \Door()' => 'throws \LogicException', '$this = new \Door()->open()' => 'returns 1']],
        ];
        yield 'one object held twice and two equal ones' => [
            self::POINT . 'final class Pair { private ?P $l; private ?P $r; #[Ensures(\'$this->l === null && $this->r === null\')] public function __construct() { $this->l = null; $this->r = null; } #[Modifies(\'$this\')] #[Ensures(\'$this->l === $p && $this->r === $p\')] public function both(P $p): void { $this->l = $p; $this->r = $p; } #[Modifies(\'$this\')] #[Ensures(\'$this->l === $p && $this->r === $q\')] public function each(P $p, P $q): void { $this->l = $p; $this->r = $q; } #[Ensures(\'$result === ($this->l !== null && $this->l === $this->r)\')] public function shared(): bool { return $this->l !== null && $this->l === $this->r; } #[Ensures(\'$result === ($this->l === $p)\')] public function holds(P $p): bool { return $this->l === $p; } }',
            ['$this->r = $p' => '$this->r = new P($p->x())', '$this->l === $this->r; }' => '$this->l == $this->r; }', 'return $this->l === $p' => 'return $this->l == $p'],
            [
                'Pair::shared' => ['$this = new \Pair()->both(new \P(3))' => 'returns true', '$this = new \Pair()->each(new \P(3), new \P(3))' => 'returns false'],
                'Pair::holds' => ['$p = new \P(3), $this = new \Pair()->both(new \P(3))' => 'returns false'],
            ],
        ];
        yield 'objects changed before they are held' => [
            self::POINT . 'final class Box { private P $p; #[Modifies(\'$p\')] #[Ensures(\'$this->p === $p && $p->x === 7\')] public function __construct(P $p) { $p->seven(); $this->p = $p; } #[Modifies(\'$this\')] #[Ensures(\'$this->p === $p\')] public function put(P $p): void { $this->p = $p; } #[Ensures(\'$result === $this->p->x\')] public function x(): int { return $this->p->x(); } }',
            ['$p->seven(); $this->p = $p' => '$this->p = $p', '{ $this->p = $p; } #[Ensures' => '{} #[Ensures'],
            ['Box::x' => ['$this = new \Box(new \P(3))' => 'returns 7', '$this = new \Box(new \P(3))->put(new \P(0))' => 'returns 0']],
        ];
        yield 'an object replaced within one it is given' => [
            self::POINT . 'final class Slot { private P $p; #[Ensures(\'$this->p === $p\')] public function __construct(P $p) { $this->p = $p; } #[Modifies(\'$this\')] #[Ensures(\'$this->p === $p\')] public function put(P $p): void { $this->p = $p; } #[Ensures(\'$result === ($this->p === $p)\')] public function holds(P $p): bool { return $this->p === $p; } } final class Owner { private Slot $slot; private P $p; #[Modifies(\'$slot\')] #[Ensures(\'$this->slot === $slot && $this->p === $p && $slot->p === $p\')] public function __construct(Slot $slot, P $p) { $slot->put($p); $this->slot = $slot; $this->p = $p; } #[Ensures(\'$result === ($this->slot->p === $this->p)\')] public function same(): bool { return $this->slot->holds($this->p); } }',
            ['$slot->put($p);' => '$slot->put(new P($p->x()));'],
            ['Owner::same' => ['$this = new \Owner(new \Slot(new \P(3)), new \P(0))' => 'returns true']],
        ];
        yield 'an object that holds itself' => [
            'final class Node { private ?Node $next; #[Ensures(\'$this->next === null\')] public function __construct() { $this->next = null; } #[Modifies(\'$this\')] #[Ensures(\'$this->next === $this\')] public function close(): void { $this->next = $this; } #[Modifies(\'$this\')] #[Ensures(\'$this->next === $n\')] public function link(Node $n): void { $this->next = $n; } #[Ensures(\'$result === ($this->next === $this)\')] public function closed(): bool { return $this->next === $this; } }',
            ['$this->next = $this;' => '$this->next = new Node();', 'return $this->next === $this' => 'return $this->next !== null'],
            ['Node::closed' => ['$this = new \Node()' => 'returns false', '$this = new \Node()->close()' => 'returns true', '$this = new \Node()->link(new \Node())' => 'returns false']],
        ];
        yield 'arrays as state' => [
            'final class Log { /** @var array<string, int> */ private array $xs; #[Ensures(\'$this->xs === []\')] public function __construct() { $this->xs = []; } /** @param array<string, int> $xs */ #[Modifies(\'$this\')] #[Ensures(\'$this->xs === $xs\')] public function put(array $xs): void { $this->xs = $xs; } /** @return array<string, int> */ #[Ensures(\'$result === $this->xs\')] public function all(): array { return $this->xs; } }',
            ['$this->xs = $xs' => '$this->xs = $this->xs'],
            ['Log::all' => ['$this = new \Log()' => 'returns []', '$this = new \Log()->put([\'a\' => 3, \'b\' => 5])' => 'returns [\'a\' => 3, \'b\' => 5]']],
        ];
        yield 'states that differ only in which properties hold one object' => [
            'final class E { #[Ensures(\'true\')] public function __construct() {} } final class Trio { private E $a; private E $b; private E $c; #[Ensures(\'$this->a === $e && $this->b === $e && $this->c === $e\')] public function __construct(E $e) { $this->a = $e; $this->b = $e; $this->c = $e; } #[Modifies(\'$this\')] #[Ensures(\'$this->a === $e && $this->b === $e && $this->c === $f\')] public function left(E $e, E $f): void { $this->a = $e; $this->b = $e; $this->c = $f; } #[Modifies(\'$this\')] #[Ensures(\'$this->a === $e && $this->b === $f && $this->c === $f\')] public function right(E $e, E $f): void { $this->a = $e; $this->b = $f; $this->c = $f; } #[Ensures(\'$result === ($this->a === $this->b)\')] public function paired(): bool { return $this->a === $this->b; } }',
            ['$this->b = $f; $this->c = $f' => '$this->b = $e; $this->c = $f'],
            ['Trio::paired' => ['$this = new \Trio(new \E())->left(new \E(), new \E())' => 'returns true', '$this = new \Trio(new \E())->right(new \E(), new \E())' => 'returns false']],
        ];
        yield 'equal arrays with different next keys' => [
            'final class Slots { /** @var array<int, int> */ private array $xs; #[Ensures(\'$this->xs === []\')] public function __construct() { $this->xs = []; } #[Modifies(\'$this\')] #[Ensures(\'\count($this->xs) === 0\')] public function cycle(): void { $xs = []; $xs[] = 1; unset($xs[0]); $this->xs = $xs; } #[Requires(\'\count($this->xs) === 0 && \PHPVerify\nextKey($this->xs) < 9\')] #[Ensures(\'$result === (\PHPVerify\nextKey($this->xs) === 0)\')] public function fresh(): bool { $xs = $this->xs; $xs[] = 5; return \array_key_exists(0, $xs); } }',
            ['unset($xs[0]); $this->xs = $xs' => '$this->xs = []'],
            ['Slots::fresh' => ['$this = new \Slots()' => 'returns true', '$this = new \Slots()->cycle()' => 'returns false']],
        ];
        yield 'arguments only the precondition of a setup call allows' => [
            '#[Invariant(\'$this->n >= 0 && $this->n <= 50\')] final class Lock { private int $n; #[Ensures(\'$this->n === 0\')] public function __construct() { $this->n = 0; } #[Requires(\'$code * 2 === 84\')] #[Modifies(\'$this\')] #[Ensures(\'$this->n === $code\')] public function enter(int $code): void { $this->n = $code; } #[Ensures(\'$result === ($this->n === 42)\')] public function open(): bool { return $this->n === 42; } }',
            ['$this->n = $code' => '$this->n = 41'],
            ['Lock::open' => ['$this = new \Lock()' => 'returns false', '$this = new \Lock()->enter(42)' => 'returns true']],
        ];
    }

    public function testSetupCallsNeverThrow(): void
    {
        $illegal = '/^(add|cancel|confirm|pay)*(cancel|pay)(add|cancel|confirm|pay)|confirm(add|confirm)|^(confirm|pay)|(add)pay/';
        $sequences = [];
        foreach ($this->plansOf(self::ORDER) as $plan) {
            foreach ($plan->cases as $case) {
                $sequences[] = implode('', self::calls($case));
            }
        }

        self::assertContains('addconfirmpay', $sequences);
        self::assertSame([], preg_grep($illegal, $sequences));
    }

    public function testTestsRunTheSequenceOnTheRealObject(): void
    {
        $file = $this->render(['up' => $this->plansOf(self::COUNTER)['Counter::n']])['CounterContractTest.php'];

        self::assertStringContainsString('static function (): \Counter { $object = new \Counter(); $object->up(); $object->up(); return $object; }', $file);
        self::assertStringContainsString("        \$subject = \$subject();\n        self::assertSame(", $file);
        self::assertStringNotContainsString('Reflection', $file);
    }

    public function testAFailingSetupIsNotTheExpectedException(): void
    {
        $source = 'final class Door { private int $n; #[Ensures(\'$this->n === 0\')] public function __construct() { $this->n = 0; } #[Modifies(\'$this\')] #[Ensures(\'$this->n === 1\')] public function open(): void { $this->n = 1; } #[Ensures(\'$this->n === 0\')] #[Throws(\LogicException::class, ensures: \'$this->n !== 0\')] public function enter(): void { if ($this->n !== 0) { throw new \LogicException(); } } }';
        $files = $this->render($this->plansOf($source));

        self::assertStringContainsString('OK (1 test', $this->execute($files, $source));
        self::assertStringContainsString('Tests: 1, Assertions: 0, Errors: 1', $this->execute($files, str_replace('$this->n = 1;', 'throw new \LogicException();', $source)));
    }

    /**
     * @param list<string> $notes
     */
    #[DataProvider('unestablished')]
    public function testStatesThatAreNotEstablishedAreNotUsed(string $methods, array $notes, bool $decided = true): void
    {
        $plan = $this->plansOf('#[Ensures(\'$result > 0\')] function any(): int { return 1; } #[Ensures(\'true\')] #[Throws(\LogicException::class)] function risky(): void {} final class C { private int $n; #[Ensures(\'$this->n === 0\')] public function __construct() { $this->n = 0; } ' . $methods . ' } #[Ensures(\'$result === 1\')] function f(C $c): int { return 1; }')['f'];

        self::assertSame(['$c = new \C()' => 'returns 1'], self::outcomes($plan));
        self::assertSame($notes, $plan->notes);
        self::assertSame($decided, $plan->decided);
    }

    /**
     * @return iterable<string, array{0: string, 1: list<string>, 2?: bool}>
     */
    public static function unestablished(): iterable
    {
        yield 'open value' => ['#[Modifies(\'$this\')] #[Ensures(\'$this->n > 0\')] public function set(): void { $this->n = any(); }', ['Some states after C::set() were not explored: the value of property $n is not established.']];
        yield 'possible exception' => ['#[Modifies(\'$this\')] #[Ensures(\'$this->n === 1\')] #[Throws(\LogicException::class)] public function set(): void { risky(); $this->n = 1; }', ['Some states after C::set() were not explored: the method may throw.']];
        yield 'certain exception' => ['#[Modifies(\'$this\')] #[Ensures(\'false\')] #[Throws(\LogicException::class)] public function set(): void { throw new \LogicException(); }', []];
        yield 'precondition no object satisfies' => ['#[Requires(\'$this->n === 5\')] #[Modifies(\'$this\')] #[Ensures(\'$this->n === 1\')] public function set(): void { $this->n = 1; }', []];
        yield 'identity separate arguments cannot have' => ['#[Requires(\'$a === $b\')] #[Modifies(\'$this\')] #[Ensures(\'$this->n === 1\')] public function set(C $a, C $b): void { $this->n = 1; }', ['Some states after C::set() were not explored: the method does not accept the arguments.']];
        yield 'loop over a large integer' => ['#[Requires(\'$m === 20000\')] #[Modifies(\'$this\')] #[Ensures(\'$this->n === 1\')] public function set(int $m): void { /** @invariant true @variant $m */ while ($m > 0) { $m = $m - 1; } $this->n = 1; }', ['Some states after C::set() were not explored: the code has a loop, which integers beyond 10000 may repeat for too long']];
        yield 'disproved method' => ['#[Modifies(\'$this\')] #[Ensures(\'$this->n === 2\')] public function set(): void { $this->n = 1; }', ['States after C::set() were not explored: it is not verified.'], false];
        yield 'private method' => ['#[Modifies(\'$this\')] #[Ensures(\'$this->n === 1\')] private function set(): void { $this->n = 1; }', []];
        yield 'method without a contract' => ['public function set(): void { $this->n = 1; }', []];
    }

    public function testConstructorsAreNotCalledWithIdentitiesTheyDoNotAccept(): void
    {
        $plan = $this->plansOf(self::POINT . 'final class C { private ?P $p; #[Requires(\'$a === $b\')] #[Ensures(\'$this->p === $a\')] public function __construct(P $a, P $b) { $this->p = $a; } #[Ensures(\'$result === ($this->p === null)\')] public function none(): bool { return $this->p === null; } }')['C::none'];

        self::assertSame([], $plan->cases);
        self::assertSame(['No C object can be constructed: the constructor does not accept the arguments.'], $plan->notes);
    }

    public function testPreconditionsAreNotMetByAnUnknownNextKey(): void
    {
        $plans = $this->plansOf('/** @return array<int, int> */ #[Ensures(\'\count($result) === 0\')] function blank(): array { $xs = []; $xs[20] = 1; unset($xs[20]); return $xs; } final class C { /** @var array<int, int> */ private array $xs; private int $n; #[Ensures(\'$this->xs === [7] && $this->n === 0\')] public function __construct() { $this->xs = [7]; $this->n = 0; } #[Modifies(\'$this->xs\')] #[Ensures(\'\count($this->xs) === 0\')] public function clear(): void { $this->xs = blank(); } #[Requires(\'\count($this->xs) === 0 && \PHPVerify\nextKey($this->xs) === 0\')] #[Modifies(\'$this->n\')] #[Ensures(\'$this->n === 1\')] public function mark(): void { $xs = $this->xs; $xs[] = 5; $this->n = \array_key_exists(0, $xs) ? 1 : 2; } #[Ensures(\'$result === $this->n\')] public function n(): int { return $this->n; } #[Requires(\'\count($this->xs) === 0 && \PHPVerify\nextKey($this->xs) === 0\')] #[Ensures(\'$result === 1\')] public function fresh(): int { $xs = $this->xs; $xs[] = 5; return \array_key_exists(0, $xs) ? 1 : 2; } }');

        self::assertSame(['$this = new \C()' => 'returns 0'], self::outcomes($plans['C::n']));
        self::assertSame([], $plans['C::fresh']->cases);
        self::assertContains('Some states after C::clear() were not explored: the value of property $xs is not established.', $plans['C::fresh']->notes);
    }

    public function testEqualStatesAreUsedOnce(): void
    {
        $plan = $this->plansOf('final class Lamp { private bool $on; #[Ensures(\'$this->on === false\')] public function __construct() { $this->on = false; } #[Modifies(\'$this\')] #[Ensures(\'$this->on === !\PHPVerify\old($this->on)\')] public function toggle(): void { $this->on = !$this->on; } #[Ensures(\'$result === $this->on\')] public function on(): bool { return $this->on; } }')['Lamp::on'];

        self::assertSame(['$this = new \Lamp()' => 'returns false', '$this = new \Lamp()->toggle()' => 'returns true'], self::outcomes($plan));
        self::assertSame([], $plan->notes);
    }

    /**
     * @param list<string> $results
     */
    #[DataProvider('limits')]
    public function testSequencesAreLimited(GenerationLimitsPolicy $limits, array $results, ?string $note): void
    {
        $plan = $this->plansOf(self::COUNTER, $limits)['Counter::n'];

        self::assertSame($results, array_values(self::outcomes($plan)));
        self::assertSame($note === null ? [] : [$note], $plan->notes);
    }

    /**
     * @return iterable<string, array{GenerationLimitsPolicy, list<string>, string|null}>
     */
    public static function limits(): iterable
    {
        yield 'no calls' => [new GenerationLimitsPolicy(calls: 0), ['returns 0'], null];
        yield 'one call' => [new GenerationLimitsPolicy(calls: 1), ['returns 0', 'returns 1'], 'States of Counter that need more than 1 method calls were not explored.'];
        yield 'default' => [new GenerationLimitsPolicy(), ['returns 0', 'returns 1', 'returns 2', 'returns 3'], 'States of Counter that need more than 3 method calls were not explored.'];
        yield 'one state' => [new GenerationLimitsPolicy(states: 1), ['returns 0', 'returns 1'], 'Further states of Counter were not explored: at most 1 are, a share of them for each length of a sequence.'];
        yield 'no queries' => [new GenerationLimitsPolicy(setupSolverCalls: 0), ['returns 0'], 'Further states of Counter were not explored. The limit of 0 solver queries was reached.'];
    }

    public function testArgumentsOfSetupCallsAreLimited(): void
    {
        $source = 'final class V { private int $n; #[Ensures(\'$this->n === 9\')] public function __construct() { $this->n = 9; } #[Modifies(\'$this\')] #[Ensures(\'$this->n === $n\')] public function set(int $n): void { $this->n = $n; } #[Ensures(\'$result === $this->n\')] public function n(): int { return $this->n; } }';

        self::assertCount(2, $this->plansOf($source, new GenerationLimitsPolicy(calls: 1, setups: 1))['V::n']->cases);
        self::assertCount(4, $this->plansOf($source, new GenerationLimitsPolicy(calls: 1, setups: 3))['V::n']->cases);
    }

    public function testGenerationIsReproducible(): void
    {
        $files = fn (): array => $this->render($this->plansOf(self::ORDER, new GenerationLimitsPolicy(states: 5)));

        self::assertSame($files(), $files());
    }

    /**
     * Lists the methods that prepare the object under test.
     *
     * @return list<string> Method names.
     */
    private static function calls(TestCaseData $case): array
    {
        $object = $case->input->values['this'] ?? null;

        return $object instanceof ObjectValue ? array_map(static fn (SetupCallData $call): string => $call->method, $object->calls) : [];
    }
}
