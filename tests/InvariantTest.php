<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\FunctionVerifier;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\Verification\InvariantChecker;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Class invariants: established by constructors, assumed in visible states, re-established before calls and returns.
 */
final class InvariantTest extends TestCase
{
    private const string RANGE = <<<'PHP'
        #[\PHPVerify\Invariant('$this->low <= $this->high')]
        final class Range
        {
            private int $low;
            private int $high;

            #[\PHPVerify\Requires('$low <= $high')]
            #[\PHPVerify\Ensures('$this->low === $low && $this->high === $high')]
            public function __construct(int $low, int $high) { $this->low = $low; $this->high = $high; }

            #[\PHPVerify\Ensures('$this->low <= $this->high')]
            public function check(): int { return 1; }

            #[\PHPVerify\Requires('$a <= $b')]
            #[\PHPVerify\Modifies('$this')]
            #[\PHPVerify\Ensures('$this->low === $a && $this->high === $b')]
            public function reset(int $a, int $b): int { $this->low = $b; $this->high = $b; $this->low = $a; return 1; }

            #[\PHPVerify\Modifies('$this')]
            #[\PHPVerify\Ensures('true')]
            public function collapse(): int { $this->low = $this->high; return 1; }
        }
        PHP;

    #[DataProvider('classes')]
    public function testInvariants(string $source, string $function, VerificationStatus $expected, ?string $message = null): void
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
    public static function classes(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;

        yield 'constructor establishes the invariant' => [self::RANGE, '__construct', $verified];
        yield 'methods assume the invariant of their receiver' => [self::RANGE, 'check', $verified];
        yield 'invariant may be broken in between' => [self::RANGE, 'reset', $verified];

        yield 'constructor must establish the invariant' => [str_replace("#[\\PHPVerify\\Requires('\$low <= \$high')]", '', self::RANGE), '__construct', $unknown, 'Cannot establish class invariant.'];

        yield 'method must re-establish the invariant' => [str_replace('$this->high = $b; $this->low = $a;', '$this->high = $a; $this->low = $b;', str_replace("#[\\PHPVerify\\Ensures('\$this->low === \$a && \$this->high === \$b')]", "#[\\PHPVerify\\Ensures('true')]", self::RANGE)), 'reset', $unknown, 'Cannot establish class invariant.'];

        yield 'calls require the invariant of what they receive' => [str_replace('$this->high = $b; $this->low = $a;', '$this->check(); $this->high = $b; $this->low = $a;', self::RANGE), 'reset', $unknown, 'Cannot establish class invariant.'];

        yield 'unreachable broken return' => [str_replace('$this->low = $a; return 1;', 'if ($a !== $a) { return 1; } $this->low = $a; return 1;', self::RANGE), 'reset', $verified];

        yield 'constrained properties are written only through $this' => [<<<'PHP'
            #[\PHPVerify\Invariant('$this->n >= 0')]
            final class Natural
            {
                #[\PHPVerify\Requires('$n >= 0')]
                #[\PHPVerify\Ensures('true')]
                public function __construct(private int $n) {}
                #[\PHPVerify\Modifies('$m')]
                #[\PHPVerify\Ensures('true')]
                public static function zero(Natural $m): int { $m->n = 0; return 1; }
            }
            PHP, 'zero', $unknown, 'can only be written through $this'];

        yield 'invariant reading a public mutable property' => [<<<'PHP'
            #[\PHPVerify\Invariant('$this->n >= 0')]
            final class Open
            {
                public int $n = 0;
                #[\PHPVerify\Ensures('true')]
                public function read(): int { return 1; }
            }
            PHP, 'read', $unknown, 'Unsupported invariant'];

        yield 'invariant over nested mutable state' => [<<<'PHP'
            final class Inner { public int $x = 0; }
            #[\PHPVerify\Invariant('$this->inner->x >= 0')]
            final class Outer
            {
                #[\PHPVerify\Ensures('true')]
                public function __construct(private Inner $inner) {}
            }
            PHP, '__construct', $unknown, 'Unsupported invariant'];

        yield 'invariant reading an object property' => [<<<'PHP'
            final class Inner { public int $x = 0; }
            #[\PHPVerify\Invariant('$this->inner !== null')]
            final class Outer
            {
                #[\PHPVerify\Ensures('true')]
                public function __construct(private ?Inner $inner) {}
            }
            PHP, '__construct', $unknown, 'Unsupported invariant'];

        yield 'constructors with weak contracts establish the invariant' => [<<<'PHP'
            #[\PHPVerify\Invariant('$this->n >= 0')]
            final class Natural
            {
                #[\PHPVerify\Requires('$n >= 0')]
                #[\PHPVerify\Ensures('true')]
                public function __construct(private int $n) {}
                #[\PHPVerify\Ensures('$result >= 0')]
                public function get(): int { return $this->n; }
            }
            #[\PHPVerify\Ensures('$result >= 0')]
            function make(): int { $n = new Natural(5); return $n->get(); }
            PHP, 'make', $verified];

        yield 'invariants of untrusted objects need initialized properties' => [<<<'PHP'
            #[\PHPVerify\Invariant('$this->n === $this->n')]
            final class Weird
            {
                private int $n = 0;
                public function set(): int { $this->n = 1; return 1; }
                #[\PHPVerify\Ensures('true')]
                public static function id(Weird $w): int { return 1; }
            }
            #[\PHPVerify\Ensures('true')]
            function pass(Weird $w): int { return Weird::id($w); }
            PHP, 'pass', $unknown, 'Cannot establish class invariant.'];

        yield 'invariant reading another variable' => [<<<'PHP'
            #[\PHPVerify\Invariant('$x >= 0')]
            final class Strange
            {
                #[\PHPVerify\Ensures('true')]
                public function read(): int { return 1; }
            }
            PHP, 'read', $unknown, 'Unsupported invariant'];

        yield 'invariant calling a method' => [<<<'PHP'
            #[\PHPVerify\Invariant('$this->ok()')]
            final class Strange
            {
                #[\PHPVerify\Ensures('true')]
                public function ok(): bool { return true; }
            }
            PHP, 'ok', $unknown, 'Unsupported invariant'];

        yield 'readonly properties may be constrained' => [<<<'PHP'
            #[\PHPVerify\Invariant('$this->min <= $this->max')]
            final class Bounds
            {
                #[\PHPVerify\Requires('$min <= $max')]
                #[\PHPVerify\Ensures('true')]
                public function __construct(public readonly int $min, public readonly int $max) {}
            }
            #[\PHPVerify\Ensures('$b->min <= $b->max')]
            function ordered(Bounds $b): int { return 1; }
            PHP, 'ordered', $verified];

        yield 'class without constructor is not trusted to hold its invariant' => [<<<'PHP'
            #[\PHPVerify\Invariant('$this->n === 0')]
            final class Zero
            {
                private int $n = 0;
                #[\PHPVerify\Ensures('$z->n === 0')]
                public static function read(Zero $z): int { return 1; }
            }
            PHP, 'read', $unknown];
    }

    #[DataProvider('clients')]
    public function testClients(string $source, string $function, VerificationStatus $expected, ?string $message = null): void
    {
        $this->testInvariants(self::RANGE . "\n" . $source, $function, $expected, $message);
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function clients(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;

        yield 'supplied objects of trusted classes satisfy the invariant' => [<<<'PHP'
            #[\PHPVerify\Ensures('$r->low <= $r->high')]
            function ordered(Range $r): int { return 1; }
            PHP, 'ordered', $verified];

        yield 'new objects satisfy the invariant' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function make(): int { $r = new Range(1, 2); return $r->check(); }
            PHP, 'make', $verified];

        yield 'objects keep the invariant after calls' => [<<<'PHP'
            #[\PHPVerify\Requires('$a <= $b')]
            #[\PHPVerify\Modifies('$r')]
            #[\PHPVerify\Ensures('$r->low <= $r->high')]
            function moved(Range $r, int $a, int $b): int { $r->reset($a, $b); return $r->check(); }
            PHP, 'moved', $verified];

        yield 'objects read from properties are not assumed to satisfy it' => [<<<'PHP'
            final class Holder
            {
                #[\PHPVerify\Ensures('$this->range === $range')]
                public function __construct(public readonly Range $range) {}
            }
            #[\PHPVerify\Ensures('$h->range->low <= $h->range->high')]
            function nested(Holder $h): int { return 1; }
            PHP, 'nested', $unknown];

        yield 'calls with weak contracts keep the invariant' => [<<<'PHP'
            #[\PHPVerify\Modifies('$r')]
            #[\PHPVerify\Ensures('true')]
            function collapsed(Range $r): int { $r->collapse(); return $r->check(); }
            PHP, 'collapsed', $verified];

        yield 'returning null needs no invariant' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function none(): ?Range { return null; }
            PHP, 'none', $verified];

        yield 'nullable objects satisfy it when present' => [<<<'PHP'
            #[\PHPVerify\Ensures('$r === null || $r->low <= $r->high')]
            function maybe(?Range $r): int { return 1; }
            PHP, 'maybe', $verified];
    }

    public function testUntrustedClassesAreNotAssumedToSatisfyTheirInvariant(): void
    {
        $source = str_replace('public function check(): int { return 1; }', 'public function check(): int { return 1; } public function bad(): int { $this->low = 5; return 1; }', self::RANGE)
            . "\n#[\\PHPVerify\\Ensures('\$r->low <= \$r->high')]\nfunction ordered(Range \$r): int { return 1; }";

        self::assertSame(VerificationStatus::Unknown, $this->resultOf($source, 'ordered')->status);
    }

    /**
     * A method without a contract that changes properties out of the scanner's syntactic sight leaves the class
     * untrusted, so its invariant is not assumed of supplied objects.
     */
    #[DataProvider('hiddenWriters')]
    public function testHiddenWritersLeaveTheClassUntrusted(string $writer): void
    {
        $source = str_replace('public function check(): int { return 1; }', "public function check(): int { return 1; } public function corrupt(): int { {$writer} return 1; }", self::RANGE)
            . "\n#[\\PHPVerify\\Ensures('\$r->low <= \$r->high')]\nfunction ordered(Range \$r): int { return 1; }";
        $result = $this->resultOf($source, 'ordered');

        self::assertSame(VerificationStatus::Unknown, $result->status, $result->message);
    }

    /**
     * Runs the hidden writers in PHP and checks that they break the invariant.
     */
    #[DataProvider('runnableHiddenWriters')]
    public function testHiddenWritersBreakTheInvariantInPhp(string $writer): void
    {
        $namespace = 'PHPVerifyHiddenRun' . bin2hex(random_bytes(4));
        $class = str_replace('public function check(): int { return 1; }', "public function check(): int { return 1; } public function corrupt(): int { {$writer} return 1; }", preg_replace('/#\[[^\n]*\]\n/', '', self::RANGE) ?? self::fail('No class.'));
        // The class body is fixed test data; a fresh namespace keeps each run's class distinct.
        eval("namespace {$namespace}; {$class}");
        $range = new ("\\{$namespace}\\Range")(0, 1);
        $range->corrupt();

        self::assertFalse((fn (): bool => $this->low <= $this->high)->call($range));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hiddenWriters(): iterable
    {
        yield from self::runnableHiddenWriters();
        yield 'include' => ['include \'corrupt.php\';'];
        yield 'require' => ['require \'corrupt.php\';'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function runnableHiddenWriters(): iterable
    {
        yield 'eval' => ['eval(\'$this->low = 5;\');'];
        yield 'property referenced in an array' => ['$r = [&$this->low]; $r[0] = 5;'];
    }

    /**
     * Runs the range in PHP and checks that its invariant holds after every public operation.
     */
    public function testRangeAgreesWithPhp(): void
    {
        $namespace = 'PHPVerifyInvariantRun' . bin2hex(random_bytes(4));
        $class = preg_replace('/#\[[^\n]*\]\n/', '', self::RANGE) ?? self::fail('No class.');
        // The class body is fixed test data; a fresh namespace keeps each run's class distinct.
        eval("namespace {$namespace}; {$class}");
        $range = "\\{$namespace}\\Range";
        $holds = static fn (object $r): bool => (fn (): bool => $this->low <= $this->high)->call($r);
        foreach ([[-2, 3], [0, 0], [4, 9]] as [$low, $high]) {
            $r = new $range($low, $high);
            self::assertTrue($holds($r));
            $r->reset($high - 1, $high + 1);
            self::assertTrue($holds($r));
        }
    }

    public function testInvariantCheckerCanBeReplaced(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $ignoring = new readonly class ($parser, $solver) extends FunctionVerifier {
            protected function invariants(): InvariantChecker
            {
                return new class (new ExpressionCompiler()) extends InvariantChecker {
                    public function holds(ExpressionData $value, HeapData $heap, string $path = 'true'): string
                    {
                        return 'true';
                    }
                };
            }
        };
        $source = '<?php ' . str_replace("#[\\PHPVerify\\Requires('\$low <= \$high')]", '', self::RANGE);
        $results = (new SourceVerifier($solver, $parser, $ignoring))->verify($source);

        self::assertSame(VerificationStatus::Verified, $results[0]->status, $results[0]->message);
    }

    private function resultOf(string $source, string $function): VerificationResult
    {
        $results = (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3'), (new ParserFactory())->createForHostVersion()))->verify("<?php {$source}");
        $matching = array_values(array_filter($results, static fn (VerificationResult $result): bool => $result->name === $function));

        return $matching[count($matching) - 1] ?? self::fail("No result for {$function}.");
    }
}
