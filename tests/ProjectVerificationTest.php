<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Heap\HeapScope;
use PHPVerify\Contract\ClassRegistry;
use PHPVerify\Contract\TypeMapper;
use PHPVerify\Project\Data\FileResultData;
use PHPVerify\Project\Data\SourceFileData;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Contracts, constructors, methods and exceptions used across separately parsed files.
 */
final class ProjectVerificationTest extends TestCase
{
    private const string MONEY = <<<'PHP'
        <?php
        namespace Shop\Model;
        use PHPVerify\{Ensures, Requires};
        final readonly class Money
        {
            #[Requires('$amount >= 0 && $amount <= 1000')]
            #[Ensures('$this->amount === $amount')]
            public function __construct(public int $amount) {}
            #[Ensures('$result === $this->amount')]
            public function amount(): int { return $this->amount; }
            #[Requires('$amount >= 0 && $amount <= 1000')]
            #[Ensures('$result->amount === $amount')]
            public static function of(int $amount): Money { return new Money($amount); }
        }
        PHP;

    private const string TWICE = '<?php namespace Lib; #[\PHPVerify\Requires(\'$x >= 0 && $x <= 1000\')] #[\PHPVerify\Ensures(\'$result === 2 * $x\')] function twice(int $x): int { return $x + $x; }';

    private const string CALL_TWICE = '#[\PHPVerify\Ensures(\'$result === 10\')] function ten(): int { return twice(5); }';

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('projects')]
    public function testProjects(array $files, string $declaration, VerificationStatus $expected, string $message = ''): void
    {
        foreach ([$files, array_reverse($files, true)] as $ordered) {
            $result = self::declarations($ordered)[$declaration];

            self::assertSame($expected, $result->status, $result->message);
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * @return iterable<string, array{array<string, string>, string, VerificationStatus, 3?: string}>
     */
    public static function projects(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;
        $service = static fn (string $body, string $ensures = '$result === 5'): string => <<<PHP
            <?php
            namespace Shop\\Service;
            use Shop\\Model\\Money as Cash;
            final class Till
            {
                #[\\PHPVerify\\Ensures('{$ensures}')]
                public static function run(): int { {$body} }
            }
            PHP;
        $run = 'Shop\Service\Till::run';

        yield 'constructor and method' => [['a' => self::MONEY, 'b' => $service('$m = new Cash(5); return $m->amount();')], $run, $verified];
        yield 'static factory and property' => [['a' => self::MONEY, 'b' => $service('$m = Cash::of(5); return $m->amount;')], $run, $verified];
        yield 'wrong claim about another file' => [['a' => self::MONEY, 'b' => $service('$m = new Cash(5); return $m->amount();', '$result === 6')], $run, $unknown, 'do not follow from the callee contracts'];
        yield 'unmet precondition of another file' => [['a' => self::MONEY, 'b' => $service('$m = new Cash(-1); return 5;')], $run, $unknown, 'Cannot establish callee precondition.'];
        yield 'missing dependency' => [['b' => $service('$m = new Cash(5); return $m->amount();')], $run, $unknown, 'Shop\Model\Money: only final classes declared in the analysed source'];
        yield 'dependency without a contract' => [
            ['a' => '<?php namespace Shop\Model; final class Money { public static function of(int $x): int { return $x; } }', 'b' => $service('return Cash::of(5);')],
            $run, $unknown, 'of has no contract',
        ];
        yield 'disproved dependency' => [
            ['a' => '<?php namespace Shop\Model; final class Money { #[\PHPVerify\Ensures(\'$result === $x\')] public static function of(int $x): int { return 1; } }', 'b' => $service('return Cash::of(5);')],
            $run, $unknown, 'of is disproved',
        ];
        yield 'dependency of a dependency not verified' => [
            [
                'a' => '<?php namespace Lib; #[\PHPVerify\Ensures(\'$result === 1\')] function one(): int { return 2; }',
                'b' => '<?php namespace Mid; use function Lib\one; #[\PHPVerify\Ensures(\'$result === 1\')] function mid(): int { return one(); }',
                'c' => '<?php namespace Top; use function Mid\mid; #[\PHPVerify\Ensures(\'$result === 1\')] function top(): int { return mid(); }',
            ],
            'Top\top', $unknown, 'mid is unknown',
        ];
        yield 'mutual recursion across files' => [
            [
                'a' => '<?php namespace A; #[\PHPVerify\Ensures(\'$result === 1\')] function f(): int { return \B\g(); }',
                'b' => '<?php namespace B; #[\PHPVerify\Ensures(\'$result === 1\')] function g(): int { return \A\f(); }',
            ],
            'A\f', $unknown, 'g is',
        ];

        yield 'imported function' => [['a' => self::TWICE, 'b' => '<?php namespace App; use function Lib\twice; ' . self::CALL_TWICE], 'App\ten', $verified];
        yield 'fully qualified function' => [['a' => self::TWICE, 'b' => '<?php namespace App; ' . str_replace('twice(', '\Lib\twice(', self::CALL_TWICE)], 'App\ten', $verified];
        yield 'imports of another file do not apply' => [
            ['a' => self::TWICE, 'b' => '<?php namespace App; ' . self::CALL_TWICE, 'c' => '<?php namespace App; use function Lib\twice; #[\PHPVerify\Ensures(\'$result === 2\')] function two(): int { return twice(1); }'],
            'App\ten', $unknown, 'Unsupported call to twice()',
        ];
        yield 'unqualified call may fall back to a global function' => [
            ['a' => self::TWICE, 'b' => '<?php namespace Lib; ' . self::CALL_TWICE], 'Lib\ten', $unknown, 'Import it with use function',
        ];
        yield 'unqualified call within one file' => [['a' => self::TWICE . self::CALL_TWICE], 'Lib\ten', $verified];

        $caller = '<?php namespace App; use function Lib\twice; ' . self::CALL_TWICE;
        yield 'function declared by two files' => [['a' => self::TWICE, 'b' => $caller, 'c' => self::TWICE], 'App\ten', $unknown, 'Unsupported call'];
        yield 'function also declared conditionally' => [
            ['a' => self::TWICE, 'b' => $caller, 'c' => '<?php namespace Lib; if (!\function_exists("Lib\\\\twice")) { function TWICE(int $x): int { return 0; } }'],
            'App\ten', $unknown, 'Unsupported call',
        ];
        yield 'function declared only conditionally' => [
            ['b' => $caller, 'c' => '<?php namespace Lib; if (true) { #[\PHPVerify\Ensures(\'$result === 10\')] function twice(int $x): int { return 10; } }'],
            'App\ten', $unknown, 'Unsupported call',
        ];
        yield 'class declared by two files' => [
            ['a' => self::MONEY, 'b' => $service('$m = new Cash(5); return $m->amount();'), 'c' => self::MONEY],
            $run, $unknown, 'the class is declared more than once',
        ];
        yield 'static method of a class declared by two files' => [
            ['a' => self::MONEY, 'b' => $service('Cash::of(5); return 5;'), 'c' => self::MONEY], $run, $unknown, 'Unsupported call',
        ];
        foreach (['enum', 'trait', 'interface'] as $kind) {
            yield "class name reused by an {$kind}" => [
                ['a' => self::MONEY, 'b' => $service('Cash::of(5); return 5;'), 'c' => "<?php namespace Shop\\Model; {$kind} money {}"], $run, $unknown, 'Unsupported call',
            ];
        }
        yield 'class also declared conditionally' => [
            ['a' => self::MONEY, 'b' => $service('$m = new Cash(5); return $m->amount();'), 'c' => '<?php namespace Shop\Model; if (random_int(0, 1)) { final class Money {} }'],
            $run, $unknown, 'the class is declared more than once',
        ];
        yield 'method of a class declared by two files' => [['a' => self::MONEY, 'b' => self::MONEY], 'Shop\Model\Money::amount', $unknown, 'more than once'];
        yield 'function and class of one name do not conflict' => [
            ['a' => self::TWICE, 'b' => $caller, 'c' => '<?php namespace Lib; final class Twice {}'], 'App\ten', $verified,
        ];

        $exception = '<?php namespace Err; final class Missing extends \RuntimeException {}';
        $find = '<?php namespace Repo; use Err\Missing; #[\PHPVerify\Ensures(\'$result === $id && $id > 0\')] #[\PHPVerify\Throws(Missing::class, ensures: \'$id <= 0\')] function find(int $id): int { if ($id <= 0) { throw new Missing(); } return $id; }';
        $catch = '<?php namespace App; use Err\Missing; #[\PHPVerify\Ensures(\'$result === ($id > 0)\')] function exists(int $id): bool { try { \Repo\find($id); } catch (Missing) { return false; } return true; }';
        yield 'exception declared in another file' => [['a' => $exception, 'b' => $find, 'c' => $catch], 'App\exists', $verified];
        yield 'exception declared twice' => [['a' => $exception, 'b' => $find, 'c' => $catch, 'd' => $exception], 'App\exists', $unknown];
        yield 'exception not analysed' => [['b' => $find, 'c' => $catch], 'App\exists', $unknown, 'only common PHP exceptions'];

        $interface = '<?php namespace Port; interface Rate { #[\PHPVerify\Ensures(\'$result >= 0\')] public function rate(): int; }';
        $implementation = static fn (int $rate): string => "<?php namespace App; final class Fixed implements \\Port\\Rate { #[\\PHPVerify\\Ensures('\$result === {$rate}')] public function rate(): int { return {$rate}; } }";
        yield 'interface contract of another file' => [['a' => $interface, 'b' => $implementation(3)], 'App\Fixed::rate', $verified];
        yield 'interface contract of another file broken' => [['a' => $interface, 'b' => $implementation(-3)], 'App\Fixed::rate', $unknown, 'contract compatibility'];
        yield 'interface declared twice' => [['a' => $interface, 'b' => $implementation(3), 'c' => $interface], 'App\Fixed::rate', $unknown, 'interface port\rate is declared more than once'];

        yield 'unverified writer in another file\'s class' => [
            [
                'a' => '<?php namespace M; #[\PHPVerify\Invariant(\'$this->n >= 0\')] final class Box { #[\PHPVerify\Requires(\'$n >= 0\')] #[\PHPVerify\Ensures(\'$this->n === $n\')] public function __construct(private int $n) {} public function reset(): void { $this->n = -1; } #[\PHPVerify\Ensures(\'$result === $this->n\')] public function n(): int { return $this->n; } }',
                'b' => '<?php namespace App; use M\Box; #[\PHPVerify\Ensures(\'$result >= 0\')] function read(Box $b): int { return $b->n(); }',
            ],
            'App\read', $unknown,
        ];

        foreach (['strict' => 'declare(strict_types=1);', 'weak' => ''] as $mode => $declare) {
            yield "argument needing conversion from a {$mode} file" => [
                ['a' => self::TWICE, 'b' => "<?php {$declare} namespace App; #[\\PHPVerify\\Ensures('\$result === 10')] function ten(): int { return \\Lib\\twice('5'); }"],
                'App\ten', $unknown, 'passes a value of another type to $x',
            ];
        }
    }

    public function testMethodsOfOneNameDoNotFormFalseCycles(): void
    {
        $results = self::declarations([
            'order' => '<?php namespace Shop; final class Order { #[\PHPVerify\Ensures(\'$this->line === $line\')] public function __construct(private Line $line) {} #[\PHPVerify\Ensures(\'$result === 7\')] public function total(): int { return $this->line->total(); } }',
            'line' => '<?php namespace Shop; final class Line { #[\PHPVerify\Ensures(\'true\')] public function __construct() {} #[\PHPVerify\Ensures(\'$result === 7\')] public function total(): int { $tax = new Tax(); return $tax->total(); } }',
            'tax' => '<?php namespace Shop; final class Tax { #[\PHPVerify\Ensures(\'true\')] public function __construct() {} #[\PHPVerify\Ensures(\'$result === 7\')] public function total(): int { return 7; } }',
        ]);

        foreach (['Order', 'Line', 'Tax'] as $class) {
            self::assertSame(VerificationStatus::Verified, $results["Shop\\{$class}::total"]->status, $results["Shop\\{$class}::total"]->message);
        }
    }

    public function testLoopsModelOnlyClassesTheFunctionCanReach(): void
    {
        $counter = '<?php namespace App; final class Counter { #[\PHPVerify\Ensures(\'$this->n === 0\')] public function __construct() { $this->n = 0; } public int $n; }';
        $loop = <<<'PHP'
            <?php
            namespace App;
            #[\PHPVerify\Requires('$times >= 0 && $times <= 100')]
            #[\PHPVerify\Ensures('$result === $times')]
            function count(int $times): int
            {
                $counter = new Counter();
                $i = 0;
                /**
                 * @invariant $i >= 0 && $i <= $times && $counter->n === $i
                 * @variant $times - $i
                 */
                while ($i < $times) { $counter->n = $counter->n + 1; $i++; }
                return $counter->n;
            }
            PHP;
        $unrelated = '';
        for ($class = 0; $class < 150; $class++) {
            $unrelated .= " final class Unrelated{$class} { #[\\PHPVerify\\Ensures('true')] public function __construct(private int \$a, private string \$b, private bool \$c) {} public function n(): int { return 1; } }";
        }

        $result = self::declarations(['counter' => $counter, 'loop' => $loop, 'unrelated' => "<?php namespace Other;{$unrelated}"])['App\count'];

        self::assertSame(VerificationStatus::Verified, $result->status, $result->message);
    }

    public function testUnsupportedClassIsLocatedInEachFileUsingIt(): void
    {
        $use = static fn (string $name, string $padding): string => "<?php\n{$padding}#[\\PHPVerify\\Ensures('true')]\nfunction {$name}(): int {\n\$value = new \\Lib\\Untyped();\nreturn 1; }";
        $results = self::declarations([
            'class' => '<?php namespace Lib; final class Untyped { public $value; }',
            'first' => $use('first', ''),
            'second' => $use('second', "\n\n\n\n\n\n"),
        ]);

        self::assertSame([4, 10], [$results['first']->causeLine, $results['second']->causeLine]);
    }

    public function testFunctionsLoadedByTheRunningProcessDoNotChangeResults(): void
    {
        if (!\function_exists('phpverify_loaded_helper')) {
            eval('function phpverify_loaded_helper(): void {}');
        }
        $source = <<<'PHP'
            <?php
            namespace Shop;
            use PHPVerify\{Ensures, Modifies, Requires};
            final class Counter
            {
                private int $count;
                #[Ensures('$this->count === 0')]
                public function __construct() { $this->count = 0; }
                #[Ensures('$result === $this->count')]
                public function count(): int { return $this->count; }
                #[Requires('$this->count < 1000')]
                #[Modifies('$this->count')]
                #[Ensures('$this->count === \PHPVerify\old($this->count) + 1')]
                public function increment(): void { $this->count = $this->count + 1; }
            }
            #[Requires('$counter->count < 1000')]
            #[Modifies('$counter->count')]
            #[Ensures('$counter->count === \PHPVerify\old($counter->count) + 1')]
            function phpverify_loaded_helper(Counter $counter): void { $counter->increment(); }
            #[Ensures('$result === 3')]
            function three(): int
            {
                $counter = new Counter();
                $i = 0;
                /**
                 * @invariant 0 <= $i && $i <= 3 && $counter->count === $i
                 * @variant 3 - $i
                 */
                while ($i < 3) { phpverify_loaded_helper($counter); $i = $i + 1; }

                return $counter->count();
            }
            PHP;

        $result = self::declarations(['shop' => $source])['Shop\three'];

        self::assertSame(VerificationStatus::Verified, $result->status, $result->message);
    }

    public function testClassesNamedOnlyByCalleesMayBeUsedAfterALoop(): void
    {
        $results = self::declarations([
            'cells' => <<<'PHP'
                <?php
                namespace Lib;
                final class Cell
                {
                    #[\PHPVerify\Ensures('$this->value === $value')]
                    public function __construct(public int $value) {}
                }
                #[\PHPVerify\Ensures('$result->value === $value')]
                function filled(int $value): Cell { return new Cell($value); }
                PHP,
            'client' => <<<'PHP'
                <?php
                #[\PHPVerify\Ensures('$result === 3')]
                function afterLoop(): int
                {
                    $i = 0;
                    /**
                     * @invariant 0 <= $i && $i <= 3
                     * @variant 3 - $i
                     */
                    while ($i < 3) { \Lib\filled($i); $i = $i + 1; }
                    $cell = \Lib\filled(3);

                    return $cell->value;
                }
                PHP,
        ]);

        self::assertSame(VerificationStatus::Verified, $results['afterLoop']->status, $results['afterLoop']->message);
    }

    public function testResultsKeepTheirFileAndOrder(): void
    {
        $files = self::verify(['src/twice.php' => self::TWICE, 'src/empty.php' => '<?php', 'src/Money.php' => self::MONEY]);

        self::assertSame(['src/twice.php', 'src/empty.php', 'src/Money.php'], array_column($files, 'path'));
        self::assertSame([null, null, null], array_column($files, 'error'));
        self::assertSame([['Lib\twice'], [], ['Shop\Model\Money::__construct', 'Shop\Model\Money::amount', 'Shop\Model\Money::of']], array_map(
            static fn (FileResultData $file): array => array_map(static fn (VerificationResult $result): string => $result->declaration(), $file->results),
            $files,
        ));
        self::assertSame([6, 9, 11], array_column($files[2]->results, 'line'));
        self::assertSame(['__construct', 'amount', 'of'], array_column($files[2]->results, 'name'));
    }

    public function testUnparsableFileIsReportedAndItsDeclarationsAreMissing(): void
    {
        $files = self::verify(['broken.php' => '<?php function {', 'twice.php' => self::TWICE, 'caller.php' => '<?php namespace App; ' . str_replace('twice(', '\Lib\twice(', self::CALL_TWICE)]);

        self::assertSame([], $files[0]->results);
        self::assertStringContainsString('Syntax error', (string) $files[0]->error);
        self::assertSame(VerificationStatus::Verified, $files[2]->results[0]->status);
        self::assertSame(VerificationStatus::Unknown, self::verify(['twice.php' => self::TWICE . ' function {', 'caller.php' => '<?php namespace App; ' . str_replace('twice(', '\Lib\twice(', self::CALL_TWICE)])[1]->results[0]->status);
    }

    public function testDuplicateDeclarationsAreReportedInBothFiles(): void
    {
        $files = self::verify(['a.php' => self::TWICE, 'b.php' => self::TWICE]);

        self::assertCount(1, $files[0]->results);
        self::assertCount(1, $files[1]->results);
    }

    public function testOneFileGivesTheResultsOfVerify(): void
    {
        $source = self::MONEY . ' ' . '#[Ensures(\'$result === 5\')] function five(): int { $m = Money::of(5); return $m->amount(); }';
        $verifier = new SourceVerifier(new Z3Solver());

        self::assertEquals($verifier->verify($source), $verifier->verifyProject([new SourceFileData('a.php', $source)])[0]->results);
    }

    public function testShopExampleVerifiesAndBehavesAsProved(): void
    {
        $paths = glob(__DIR__ . '/../examples/shop/src/*.php') ?: [];
        $results = self::declarations(array_combine($paths, array_map(static fn (string $path): string => (string) file_get_contents($path), $paths)));

        self::assertCount(9, $results);
        foreach ($results as $name => $result) {
            self::assertSame(VerificationStatus::Verified, $result->status, "{$name}: {$result->message}");
        }

        foreach ($paths as $path) {
            require_once $path;
        }
        foreach ([[1, 1], [1000, 1_000_000], [3, 250]] as [$quantity, $price]) {
            self::assertSame(2, \Shop\Checkout::buy($quantity, $price));
            self::assertSame($quantity * $price, \Shop\Pricing\OrderPricing::total(new \Shop\Order\OrderLine($quantity, $price), 0));
            self::assertLessThanOrEqual($quantity * $price, \Shop\Pricing\OrderPricing::total(new \Shop\Order\OrderLine($quantity, $price), 33));
        }
        self::assertFalse(\Shop\Checkout::payTwice(5));
    }

    /**
     * @param array<string, string> $files
     * @return array<string, VerificationResult>
     */
    private static function declarations(array $files): array
    {
        $results = [];
        foreach (self::verify($files) as $file) {
            foreach ($file->results as $result) {
                $results[$result->declaration()] = $result;
            }
        }

        return $results;
    }

    /**
     * @param array<string, string> $files
     * @return list<FileResultData>
     */
    private static function verify(array $files): array
    {
        return (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))
            ->verifyProject(array_map(static fn (string $path, string $source): SourceFileData => new SourceFileData($path, $source), array_keys($files), $files));
    }

    public function testMethodsNamedAlikeAreNotMistakenForARecursion(): void
    {
        $files = [
            new SourceFileData('caller.php', '<?php final class Caller { #[PHPVerify\Ensures(\'$result === 1\')] public function run(Target $target): int { return $target->go(); } }'),
            new SourceFileData('target.php', '<?php final class Target { #[PHPVerify\Ensures(\'$result === 1\')] public function go(): int { return 1; } }'),
            new SourceFileData('other.php', '<?php final class Other { #[PHPVerify\Ensures(\'$result === 1\')] public function go(Caller $caller, Target $target): int { return $caller->run($target); } }'),
        ];

        foreach ((new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))->verifyProject($files) as $file) {
            self::assertSame(VerificationStatus::Verified, $file->results[0]->status, $file->results[0]->message);
        }
    }

    public function testClassTheLoopAbstractionMissedCannotBeUsedAfterIt(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $nodes = (new NodeTraverser(new NameResolver()))->traverse($parser->parse('<?php final class Known { public int $x = 0; } final class Missed { public int $y = 0; } while (true) { $known->x = 1; }') ?? []);
        [$known, $missed] = (new ClassRegistry(array_values($nodes), new TypeMapper()))->supportedModels();
        $heaps = new HeapScope();
        $heaps->begin('heap', classes: [$known]);
        $heaps->abstractLoop($nodes[2], $heaps->entry() ?? self::fail('No heap.'));
        $heaps->touch($known);

        $this->expectException(UnsupportedException::class);
        $this->expectExceptionMessage('Unsupported use of Missed after a loop');
        $heaps->touch($missed);
    }
}
