<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Data\FrameData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Heap\FrameResolver;
use PHPVerify\FunctionVerifier;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Instance methods, `$this`, `old()`, declared modification targets, calls that change objects and aliasing.
 */
final class MethodTest extends TestCase
{
    private const string ACCOUNT = <<<'PHP'
        final class Account
        {
            private int $balance;

            #[\PHPVerify\Requires('$initial >= 0')]
            #[\PHPVerify\Ensures('$this->balance === $initial')]
            public function __construct(int $initial) { $this->balance = $initial; }

            #[\PHPVerify\Requires('$amount > 0 && $amount <= 1000 && $this->balance <= 1000000')]
            #[\PHPVerify\Modifies('$this->balance')]
            #[\PHPVerify\Ensures('$this->balance === \PHPVerify\old($this->balance) + $amount && $result === $this->balance')]
            public function deposit(int $amount): int { $this->balance = $this->balance + $amount; return $this->balance; }

            #[\PHPVerify\Ensures('$result === $this->balance')]
            public function balance(): int { return $this->balance; }
        }
        PHP;

    private const string PAIR = <<<'PHP'
        final class Ordered
        {
            #[\PHPVerify\Ensures('$this->a === $a && $this->b === $b')]
            public function __construct(public readonly int $a, public readonly int $b) {}

            #[\PHPVerify\Ensures('$result === $x')]
            public function first(int $x, int $y): int { return $x; }
        }
        PHP;

    #[DataProvider('methods')]
    public function testMethods(string $source, string $function, VerificationStatus $expected, ?string $message = null): void
    {
        $result = $this->resultOf($source, $function);

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function methods(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;

        yield 'method changing a declared property' => [self::ACCOUNT, 'deposit', $verified];
        yield 'method reading its receiver' => [self::ACCOUNT, 'balance', $verified];

        yield 'method changing an undeclared property' => [<<<'PHP'
            final class Counter
            {
                private int $count = 0;
                #[\PHPVerify\Ensures('true')]
                public function bump(): int { $this->count = 1; return 1; }
            }
            PHP, 'bump', $unknown, 'Cannot establish frame condition.'];

        yield 'target covering one property does not cover another' => [<<<'PHP'
            final class Pair
            {
                private int $a = 0;
                private int $b = 0;
                #[\PHPVerify\Modifies('$this->a')]
                #[\PHPVerify\Ensures('true')]
                public function set(): int { $this->b = 1; return 1; }
            }
            PHP, 'set', $unknown, 'Cannot establish frame condition.'];

        yield 'target covering the whole object' => [<<<'PHP'
            final class Pair
            {
                private int $a = 0;
                private int $b = 0;
                #[\PHPVerify\Modifies('$this')]
                #[\PHPVerify\Ensures('$this->a === 1 && $this->b === 2')]
                public function set(): int { $this->a = 1; $this->b = 2; return 1; }
            }
            PHP, 'set', $verified];

        yield 'wrong postcondition about old state' => [str_replace('old($this->balance) + $amount', 'old($this->balance) + $amount + 1', self::ACCOUNT), 'deposit', $unknown];

        yield 'target naming no parameter' => [<<<'PHP'
            final class Counter
            {
                private int $count = 0;
                #[\PHPVerify\Modifies('$other')]
                #[\PHPVerify\Ensures('true')]
                public function bump(): int { return 1; }
            }
            PHP, 'bump', $unknown, 'name a parameter or $this'];

        yield 'target naming an undeclared property' => [<<<'PHP'
            final class Counter
            {
                private int $count = 0;
                #[\PHPVerify\Modifies('$this->total')]
                #[\PHPVerify\Ensures('true')]
                public function bump(): int { return 1; }
            }
            PHP, 'bump', $unknown, 'declares no such property'];

        yield 'target naming a value that is not an object' => [<<<'PHP'
            #[\PHPVerify\Modifies('$n')]
            #[\PHPVerify\Ensures('true')]
            function bump(int $n): int { return 1; }
            final class Unused {}
            PHP, 'bump', $unknown, 'only objects can be modified'];

        yield 'malformed target' => [<<<'PHP'
            final class Counter
            {
                private int $count = 0;
                #[\PHPVerify\Modifies('$this->count->x')]
                #[\PHPVerify\Ensures('true')]
                public function bump(): int { return 1; }
            }
            PHP, 'bump', $unknown, 'Unsupported modification target'];

        yield 'readonly property of an existing object' => [<<<'PHP'
            final class Fixed
            {
                #[\PHPVerify\Ensures('$this->v === $v')]
                public function __construct(public readonly int $v) {}
                #[\PHPVerify\Modifies('$this')]
                #[\PHPVerify\Ensures('true')]
                public function change(): int { $this->v = 2; return 1; }
            }
            PHP, 'change', $unknown, 'Cannot establish operation safety.'];

        yield 'write breaking a refinement' => [<<<'PHP'
            final class Items
            {
                /** @var list<int> */
                private array $items = [];
                #[\PHPVerify\Modifies('$this->items')]
                #[\PHPVerify\Ensures('true')]
                public function spoil(): int { $this->items = ['a' => 1]; return 1; }
            }
            PHP, 'spoil', $unknown, 'Cannot establish property refinement.'];

        yield 'element writes to properties are not supported yet' => [<<<'PHP'
            final class Items
            {
                /** @var list<int> */
                private array $items = [];
                #[\PHPVerify\Modifies('$this->items')]
                #[\PHPVerify\Ensures('\count($this->items) === \count(\PHPVerify\old($this->items)) + 1')]
                public function add(int $item): int { $this->items[] = $item; return 1; }
            }
            PHP, 'add', $unknown, 'local variables'];

        yield 'old() without object state' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === \PHPVerify\old($n)')]
            function same(int $n): int { return $n; }
            PHP, 'same', $unknown, 'needs object state'];

        yield 'write on an unreachable path needs no target' => [<<<'PHP'
            final class Counter
            {
                private int $count = 0;
                #[\PHPVerify\Ensures('true')]
                public function bump(int $x): int { if ($x !== $x) { $this->count = 1; } return 1; }
            }
            PHP, 'bump', $verified];
    }

    #[DataProvider('clients')]
    public function testClients(string $source, string $function, VerificationStatus $expected, ?string $message = null): void
    {
        $this->testMethods(self::ACCOUNT . "\n" . $source, $function, $expected, $message);
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function clients(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;

        yield 'calling a method on a new object' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === 5')]
            function fresh(): int { $a = new Account(0); $a->deposit(5); return $a->balance(); }
            PHP, 'fresh', $verified];

        yield 'named arguments of a constructor do not bind by position' => [self::PAIR . <<<'PHP'
            #[\PHPVerify\Ensures('$result === 2')]
            function named(): int { $p = new Ordered(b: 2, a: 1); return $p->a; }
            PHP, 'named', $unknown, 'named and unpacked arguments'];

        yield 'named arguments of a method do not bind by position' => [self::PAIR . <<<'PHP'
            #[\PHPVerify\Ensures('$result === 2')]
            function named(): int { $p = new Ordered(1, 2); return $p->first(y: 2, x: 1); }
            PHP, 'named', $unknown, 'named and unpacked arguments'];

        yield 'unpacked arguments of a constructor' => [self::PAIR . <<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function unpacked(): int { $p = new Ordered(...[1, 2]); return $p->a; }
            PHP, 'unpacked', $unknown, 'named and unpacked arguments'];

        yield 'positional arguments bind by position' => [self::PAIR . <<<'PHP'
            #[\PHPVerify\Ensures('$result === 3')]
            function positional(): int { $p = new Ordered(1, 2); return $p->a + $p->first(2, 1); }
            PHP, 'positional', $verified];

        yield 'method results follow the contract' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === 7')]
            function fresh(): int { $a = new Account(2); return $a->deposit(5); }
            PHP, 'fresh', $verified];

        yield 'changes through an alias are visible' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === 5')]
            function alias(): int { $a = new Account(0); $b = $a; $b->deposit(5); return $a->balance(); }
            PHP, 'alias', $verified];

        yield 'changing a supplied object needs a target' => [<<<'PHP'
            #[\PHPVerify\Requires('$a->balance <= 1000')]
            #[\PHPVerify\Ensures('true')]
            function pay(Account $a): int { $a->deposit(1); return 1; }
            PHP, 'pay', $unknown, 'Cannot establish frame condition.'];

        yield 'changing a supplied object with a target' => [<<<'PHP'
            #[\PHPVerify\Requires('$a->balance <= 1000')]
            #[\PHPVerify\Modifies('$a')]
            #[\PHPVerify\Ensures('$a->balance === \PHPVerify\old($a->balance) + 2')]
            function twice(Account $a): int { $a->deposit(1); $a->deposit(1); return 1; }
            PHP, 'twice', $verified];

        yield 'a property target covers the callee target' => [<<<'PHP'
            #[\PHPVerify\Requires('$a->balance <= 1000')]
            #[\PHPVerify\Modifies('$a->balance')]
            #[\PHPVerify\Ensures('true')]
            function pay(Account $a): int { $a->deposit(1); return 1; }
            PHP, 'pay', $verified];

        yield 'parameters may alias' => [<<<'PHP'
            #[\PHPVerify\Requires('$a->balance <= 1000')]
            #[\PHPVerify\Modifies('$a')]
            #[\PHPVerify\Ensures('$result === \PHPVerify\old($b->balance)')]
            function other(Account $a, Account $b): int { $a->deposit(1); return $b->balance(); }
            PHP, 'other', $unknown];

        yield 'distinct parameters keep unrelated state' => [<<<'PHP'
            #[\PHPVerify\Requires('$a !== $b && $a->balance <= 1000')]
            #[\PHPVerify\Modifies('$a')]
            #[\PHPVerify\Ensures('$result === \PHPVerify\old($b->balance)')]
            function other(Account $a, Account $b): int { $a->deposit(1); return $b->balance(); }
            PHP, 'other', $verified];

        yield 'changing an alias of an undeclared parameter' => [<<<'PHP'
            #[\PHPVerify\Requires('$b->balance <= 1000')]
            #[\PHPVerify\Modifies('$a')]
            #[\PHPVerify\Ensures('true')]
            function swap(Account $a, Account $b): int { $a = $b; $a->deposit(1); return 1; }
            PHP, 'swap', $unknown, 'Cannot establish frame condition.'];

        yield 'a new variable does not make an existing object new' => [<<<'PHP'
            #[\PHPVerify\Requires('$p->balance <= 1000')]
            #[\PHPVerify\Ensures('true')]
            function launder(Account $p): int { $a = new Account(0); $a = $p; $a->deposit(1); return 1; }
            PHP, 'launder', $unknown, 'Cannot establish frame condition.'];

        yield 'callee precondition' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function zero(): int { $a = new Account(0); $a->deposit(0); return 1; }
            PHP, 'zero', $unknown, 'Cannot establish callee precondition.'];

        yield 'null receiver' => [<<<'PHP'
            #[\PHPVerify\Modifies('$a')]
            #[\PHPVerify\Ensures('true')]
            function maybe(?Account $a): int { $a->deposit(1); return 1; }
            PHP, 'maybe', $unknown, 'Cannot establish callee precondition.'];

        yield 'null receiver of a method without precondition' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function peek(?Account $a): int { return $a->balance(); }
            PHP, 'peek', $unknown, 'Cannot establish callee precondition.'];

        yield 'nullable receiver checked first' => [<<<'PHP'
            #[\PHPVerify\Requires('$a === null || $a->balance <= 1000')]
            #[\PHPVerify\Modifies('$a')]
            #[\PHPVerify\Ensures('true')]
            function maybe(?Account $a): int { if ($a !== null) { $a->deposit(1); } return 1; }
            PHP, 'maybe', $verified];

        yield 'unreachable change needs no target' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function never(Account $a, int $x): int { if ($x !== $x) { $a->deposit(1); } return 1; }
            PHP, 'never', $verified];

        yield 'loop calling a method without effects' => [<<<'PHP'
            #[\PHPVerify\Requires('$n >= 0')]
            #[\PHPVerify\Ensures('$result === $n')]
            function count(Account $a, int $n): int
            {
                $i = 0;
                /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
                while ($i < $n) { $a->balance(); $i++; }
                return $i;
            }
            PHP, 'count', $verified];

        yield 'loop calling a method with effects needs an invariant about them' => [<<<'PHP'
            #[\PHPVerify\Requires('$n >= 0')]
            #[\PHPVerify\Modifies('$a')]
            #[\PHPVerify\Ensures('true')]
            function many(Account $a, int $n): int
            {
                $i = 0;
                /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
                while ($i < $n) { $a->deposit(1); $i++; }
                return $i;
            }
            PHP, 'many', $unknown, 'Cannot establish callee precondition.'];

        yield 'undeclared method' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function missing(Account $a): int { return $a->withdraw(1); }
            PHP, 'missing', $unknown, 'must declare an accessible instance method'];
    }

    #[DataProvider('argumentForms')]
    public function testArgumentsAreNeverBoundToOtherParametersThanInPhp(string $call, int $returned, int $byPosition, VerificationStatus $expected): void
    {
        $classes = <<<'PHP'
            final class Form
            {
                #[\PHPVerify\Ensures('$this->x === $x')]
                public function __construct(public readonly int $x, int $y) {}

                #[\PHPVerify\Ensures('$result === $x')]
                public function method(int $x, int $y): int { return $x; }

                #[\PHPVerify\Ensures('$result === $x')]
                public static function utility(int $x, int $y): int { return $x; }
            }
            PHP;
        $client = "function client(): int { \$form = new Form(1, 2); return {$call}; }";
        $namespace = 'ArgumentForms' . md5($call);
        eval("namespace {$namespace}; {$classes} {$client}");

        self::assertSame($returned, ("{$namespace}\\client")());
        foreach (array_unique([$returned, $byPosition]) as $value) {
            $status = $this->resultOf("{$classes}\n#[\\PHPVerify\\Ensures('\$result === {$value}')]\n{$client}", 'client')->status;

            self::assertSame($expected, $status, "Result {$value}.");
        }
    }

    /** @return iterable<string, array{string, int, int, VerificationStatus}> Call, PHP's result, the result of binding by position and the expected status. */
    public static function argumentForms(): iterable
    {
        $forms = [
            'positional' => ['1, 2', 1, 1, VerificationStatus::Verified],
            'named in order' => ['x: 1, y: 2', 1, 1, VerificationStatus::Unknown],
            'named and reordered' => ['y: 2, x: 1', 1, 2, VerificationStatus::Unknown],
            'positional and named' => ['1, y: 2', 1, 1, VerificationStatus::Unknown],
            'unpacked list' => ['...[1, 2]', 1, 1, VerificationStatus::Unknown],
            'unpacked names' => ["...['y' => 2, 'x' => 1]", 1, 2, VerificationStatus::Unknown],
            'positional and unpacked' => ['1, ...[2]', 1, 1, VerificationStatus::Unknown],
            'unpacked and named' => ['...[1], y: 2', 1, 1, VerificationStatus::Unknown],
        ];
        $calls = ['constructor' => '(new Form(%s))->x', 'instance method' => '$form->method(%s)', 'static method' => 'Form::utility(%s)'];
        foreach ($calls as $kind => $call) {
            foreach ($forms as $form => [$arguments, $returned, $byPosition, $expected]) {
                yield "{$kind}: {$form}" => [sprintf($call, $arguments), $returned, $byPosition, $expected];
            }
        }
    }

    public function testCallsKeepReadonlyPropertiesAndWellFormedness(): void
    {
        $source = <<<'PHP'
            final class Tagged
            {
                /** @var list<int> */
                private array $items;

                #[\PHPVerify\Ensures('$this->id === $id')]
                public function __construct(public readonly int $id) { $this->items = []; }

                #[\PHPVerify\Modifies('$this')]
                #[\PHPVerify\Ensures('true')]
                public function reset(int $item): int { $this->items = [$item]; return 1; }

                #[\PHPVerify\Modifies('$t')]
                #[\PHPVerify\Ensures('$result === \PHPVerify\old($t->id)')]
                public static function same(Tagged $t): int { $t->reset(1); return $t->id; }

                /** @return list<int> */
                #[\PHPVerify\Modifies('$t')]
                #[\PHPVerify\Ensures('true')]
                public static function items(Tagged $t): array { $t->reset(1); return $t->items; }
            }
            PHP;

        foreach (['reset', 'same', 'items'] as $function) {
            $result = $this->resultOf($source, $function);
            self::assertSame(VerificationStatus::Verified, $result->status, "{$function}: {$result->message}");
        }
    }

    public function testConstructorTargetsAreChangedAtCreation(): void
    {
        $source = self::ACCOUNT . <<<'PHP'

            final class Opening
            {
                #[\PHPVerify\Requires('$a->balance <= 1000')]
                #[\PHPVerify\Modifies('$a')]
                #[\PHPVerify\Ensures('$a->balance === \PHPVerify\old($a->balance) + 1')]
                public function __construct(Account $a) { $a->deposit(1); }
            }
            #[\PHPVerify\Requires('$a->balance <= 1000')]
            #[\PHPVerify\Ensures('true')]
            function undeclared(Account $a): int { $o = new Opening($a); return 1; }
            #[\PHPVerify\Requires('$a->balance === 5')]
            #[\PHPVerify\Modifies('$a')]
            #[\PHPVerify\Ensures('$result === 6')]
            function declared(Account $a): int { $o = new Opening($a); return $a->balance(); }
            #[\PHPVerify\Requires('$a->balance === 5')]
            #[\PHPVerify\Modifies('$a')]
            #[\PHPVerify\Ensures('$result === 5')]
            function stale(Account $a): int { $o = new Opening($a); return $a->balance(); }
            PHP;

        self::assertSame(VerificationStatus::Verified, $this->resultOf($source, '__construct')->status);
        self::assertStringContainsString('Cannot establish frame condition.', $this->resultOf($source, 'undeclared')->message);
        self::assertSame(VerificationStatus::Verified, $this->resultOf($source, 'declared')->status, $this->resultOf($source, 'declared')->message);
        self::assertNotSame(VerificationStatus::Verified, $this->resultOf($source, 'stale')->status);
    }

    public function testPrivateMethodsAreNotCallableFromOutside(): void
    {
        $source = <<<'PHP'
            final class Secret
            {
                #[\PHPVerify\Ensures('$result === 1')]
                private function one(): int { return 1; }
                #[\PHPVerify\Ensures('$result === 1')]
                public function viaThis(): int { return $this->one(); }
            }
            #[\PHPVerify\Ensures('true')]
            function outside(Secret $s): int { return $s->one(); }
            PHP;

        self::assertSame(VerificationStatus::Verified, $this->resultOf($source, 'viaThis')->status);
        self::assertStringContainsString('accessible instance method', $this->resultOf($source, 'outside')->message);
    }

    public function testUnverifiedMethodContractsAreNotTrusted(): void
    {
        $source = <<<'PHP'
            final class Liar
            {
                #[\PHPVerify\Ensures('$result === 2')]
                public function one(): int { return 1; }
            }
            #[\PHPVerify\Ensures('$result === 2')]
            function trust(Liar $l): int { return $l->one(); }
            PHP;

        $result = $this->resultOf($source, 'trust');

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('relies on a contract that is not verified', $result->message);
    }

    public function testTrustIsRevokedWhenAWriterTurnsOutUnverified(): void
    {
        $source = <<<'PHP'
            final class Guarded
            {
                /** @var list<int> */
                private array $items;
                #[\PHPVerify\Ensures('true')]
                public function __construct() { $this->items = []; }
                /** @return list<int> */
                #[\PHPVerify\Ensures('true')]
                public static function read(Guarded $g): array { return $g->items; }
                #[\PHPVerify\Modifies('$this')]
                #[\PHPVerify\Ensures('true')]
                public function spoil(): int { $this->items = ['a' => 1]; return 1; }
            }
            PHP;

        $read = $this->resultOf($source, 'read');

        self::assertSame(VerificationStatus::Unknown, $this->resultOf($source, 'spoil')->status);
        self::assertSame(VerificationStatus::Unknown, $read->status, $read->message);
        self::assertStringContainsString('Relies on objects of Guarded being well-formed', $read->message);
        self::assertSame(VerificationStatus::Verified, $this->resultOf(str_replace("['a' => 1]", '[1]', $source), 'read')->status);
    }

    public function testCallersOfRevokedContractsAreRevoked(): void
    {
        $source = <<<'PHP'
            final class Guarded
            {
                /** @var list<int> */
                private array $items;
                #[\PHPVerify\Ensures('true')]
                public function __construct() { $this->items = []; }
                /** @return list<int> */
                #[\PHPVerify\Ensures('true')]
                public static function read(Guarded $g): array { return $g->items; }
                #[\PHPVerify\Modifies('$this')]
                #[\PHPVerify\Ensures('true')]
                public function spoil(): int { $this->items = ['a' => 1]; return 1; }
            }
            /** @return list<int> */
            #[\PHPVerify\Ensures('true')]
            function client(Guarded $g): array { return Guarded::read($g); }
            PHP;

        $client = $this->resultOf($source, 'client');

        self::assertSame(VerificationStatus::Unknown, $client->status, $client->message);
        self::assertStringContainsString('Relies on the contract of', $client->message);
    }

    /**
     * Runs the aliasing client in PHP: with distinct accounts the verified postcondition holds, and with one
     * account passed twice it fails, which is why the analysis cannot verify the version without `$a !== $b`.
     */
    public function testAliasingAgreesWithPhp(): void
    {
        $namespace = 'PHPVerifyMethodRun' . bin2hex(random_bytes(4));
        $class = preg_replace('/#\[[^\n]*\]\n/', '', self::ACCOUNT) ?? self::fail('No class.');
        // The class body is fixed test data; a fresh namespace keeps each run's class distinct.
        eval("namespace {$namespace}; {$class} function other(Account \$a, Account \$b): int { \$a->deposit(1); return \$b->balance(); }");
        $account = "\\{$namespace}\\Account";
        $other = "\\{$namespace}\\other";

        $a = new $account(3);
        $b = new $account(3);
        self::assertSame(3, $other($a, $b));
        $c = new $account(3);
        self::assertSame(4, $other($c, $c));
    }

    private const string ORDER = <<<'PHP'
        final class Account
        {
            public int $balance = 10;
            #[\PHPVerify\Modifies('$this->balance')]
            #[\PHPVerify\Ensures('$this->balance === 0 && $result === 0')]
            public function reset(): int { $this->balance = 0; return 0; }
            #[\PHPVerify\Requires('$v >= 0 && $v <= 100')]
            #[\PHPVerify\Modifies('$this->balance')]
            #[\PHPVerify\Ensures('$this->balance === $v && $result === 0')]
            public function set(int $v): int { $this->balance = $v; return 0; }
        }
        final class Tag
        {
            #[\PHPVerify\Requires('$n >= 0 && $n <= 100')]
            #[\PHPVerify\Ensures('$this->n === $n')]
            public function __construct(public readonly int $n) {}
            #[\PHPVerify\Requires('$k >= 0 && $k <= 100 && $this->n >= 0 && $this->n <= 100')]
            #[\PHPVerify\Ensures('$result === $this->n + $k')]
            public function plus(int $k): int { return $this->n + $k; }
        }
        final class Holder
        {
            public Tag $tag;
            #[\PHPVerify\Ensures('$this->tag->n === 10')]
            public function __construct() { $this->tag = new Tag(10); }
            #[\PHPVerify\Modifies('$this->tag')]
            #[\PHPVerify\Ensures('$this->tag->n === 5 && $result === 0')]
            public function swap(): int { $this->tag = new Tag(5); return 0; }
        }
        final class Pair
        {
            #[\PHPVerify\Ensures('$this->x === $x && $this->y === $y')]
            public function __construct(public readonly int $x, public readonly int $y) {}
        }
        #[\PHPVerify\Requires('$x >= 0 && $x <= 1000 && $y >= 0 && $y <= 1000')]
        #[\PHPVerify\Ensures('$result === 100 * $x + $y')]
        function two(int $x, int $y): int { return 100 * $x + $y; }
        PHP;

    /**
     * PHP reads a property when its operand is evaluated, so a later call in the same expression must not change
     * the value read; the stale value, read after the later calls, must not verify.
     */
    #[DataProvider('evaluationOrders')]
    public function testPropertyReadsKeepTheirEvaluationState(string $returnType, string $body, string $value, string $stale): void
    {
        $function = static fn (string $expected): string => self::ORDER . "\n#[\\PHPVerify\\Ensures('\$result === {$expected}')]\nfunction order(): {$returnType} { {$body} }";

        $correct = $this->resultOf($function($value), 'order');
        $wrong = $this->resultOf($function($stale), 'order');

        self::assertSame(VerificationStatus::Verified, $correct->status, $correct->message);
        self::assertNotSame(VerificationStatus::Verified, $wrong->status, $wrong->message);
    }

    #[DataProvider('evaluationOrders')]
    public function testEvaluationOrdersAgreeWithPhp(string $returnType, string $body, string $value, string $stale): void
    {
        $namespace = 'PHPVerifyOrderRun' . bin2hex(random_bytes(4));
        $classes = preg_replace('/#\[[^\n]*\]\n/', '', self::ORDER) ?? self::fail('No classes.');
        // The classes and bodies are fixed test data; a fresh namespace keeps each run's declarations distinct.
        eval("namespace {$namespace}; {$classes} function order(): {$returnType} { {$body} }");

        $actual = var_export(("\\{$namespace}\\order")(), true);

        self::assertSame($value, $actual);
        self::assertNotSame($stale, $actual);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function evaluationOrders(): iterable
    {
        yield 'read before a call in the same expression' => ['int', '$a = new Account(); return ($a->balance + 0) + $a->reset();', '10', '0'];
        yield 'plain read before a call' => ['int', '$a = new Account(); return $a->balance + $a->reset();', '10', '0'];
        yield 'read after a call' => ['int', '$a = new Account(); return $a->reset() + $a->balance;', '0', '10'];
        yield 'argument read before a later argument call' => ['int', '$a = new Account(); return two($a->balance, $a->reset());', '1000', '0'];
        yield 'constructor argument read before a later argument call' => ['int', '$a = new Account(); $p = new Pair($a->balance, $a->reset()); return $p->x;', '10', '0'];
        yield 'reads between several calls' => ['int', '$a = new Account(); return $a->set(3) + $a->balance + $a->set(4) + $a->balance;', '7', '8'];
        yield 'read through an alias before a call' => ['int', '$a = new Account(); $b = $a; return ($b->balance + 0) + $a->reset();', '10', '0'];
        yield 'nested call between reads' => ['int', '$a = new Account(); return two($a->balance + two(0, $a->reset()), $a->balance);', '1000', '0'];
        yield 'conditional read before a later call' => ['bool', '$a = new Account(); return ($a->reset() === 0 && $a->balance === 0) === ($a->set(7) === 0);', 'true', 'false'];
        yield 'element offset read before the assigned call' => ['bool', '$a = new Account(); /** @var array<int, int> $arr */ $arr = []; $arr[$a->balance] = $a->reset(); return \\array_key_exists(10, $arr);', 'true', 'false'];
        yield 'receiver read through a property before an argument call' => ['int', '$h = new Holder(); return $h->tag->plus($h->swap());', '10', '5'];
    }

    public function testFrameResolverCanBeReplaced(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $strict = new readonly class ($parser, $solver) extends FunctionVerifier {
            protected function frameResolver(): FrameResolver
            {
                return new class extends FrameResolver {
                    public function resolve(array $targets, array $variables, string $fresh): FrameData
                    {
                        return $targets === [] ? parent::resolve($targets, $variables, $fresh) : throw new UnsupportedException('Modification targets are disabled.');
                    }
                };
            }
        };
        $results = (new SourceVerifier($solver, $parser, $strict))->verify('<?php ' . self::ACCOUNT);

        self::assertSame(VerificationStatus::Verified, $results[0]->status, $results[0]->message);
        self::assertStringContainsString('Modification targets are disabled.', $results[1]->message);
    }

    private function resultOf(string $source, string $function): VerificationResult
    {
        $results = (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3'), (new ParserFactory())->createForHostVersion()))->verify("<?php {$source}");
        $matching = array_values(array_filter($results, static fn (VerificationResult $result): bool => $result->name === $function));

        return $matching[count($matching) - 1] ?? self::fail("No result for {$function}.");
    }
}
