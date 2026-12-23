<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\Node\Stmt;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Compiler\ContractExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Execution\ExecutionEngine;
use PHPVerify\Analysis\Heap\HeapScope;
use PHPVerify\Analysis\Heap\LoopHeapEffects;
use PHPVerify\Analysis\Semantics\MathematicalIntegerSemantics;
use PHPVerify\Contract\PhpDoc\PhpDocVariableTypes;
use PHPVerify\FunctionVerifier;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Loops whose iterations change object state or create objects.
 */
final class LoopHeapTest extends TestCase
{
    private const string CLASSES = <<<'PHP'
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
        final class Box { public int $v = 3; }
        final class Money
        {
            #[\PHPVerify\Ensures('$this->amount === $amount')]
            public function __construct(public readonly int $amount) {}
        }
        PHP;

    #[DataProvider('loops')]
    public function testLoops(string $source, string $function, VerificationStatus $expected, ?string $message = null): void
    {
        $result = $this->resultOf(self::CLASSES . "\n" . $source, $function);

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function loops(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;

        yield 'changes described by the invariant' => [<<<'PHP'
            #[\PHPVerify\Requires('$n >= 0 && $n <= 1000 && $a->balance <= 1000')]
            #[\PHPVerify\Modifies('$a')]
            #[\PHPVerify\Ensures('$a->balance === \PHPVerify\old($a->balance) + $n')]
            function fill(Account $a, int $n): int
            {
                $i = 0;
                /** @invariant 0 <= $i && $i <= $n && $a->balance === \PHPVerify\old($a->balance) + $i @variant $n - $i */
                while ($i < $n) { $a->deposit(1); $i++; }
                return $i;
            }
            PHP, 'fill', $verified];

        yield 'changed state is unknown without the invariant' => [<<<'PHP'
            #[\PHPVerify\Requires('$n >= 0 && $n <= 1000 && $a->balance <= 1000')]
            #[\PHPVerify\Modifies('$a')]
            #[\PHPVerify\Ensures('$a->balance === \PHPVerify\old($a->balance) + $n')]
            function fill(Account $a, int $n): int
            {
                $i = 0;
                /** @invariant 0 <= $i && $i <= $n && $a->balance <= 1000 + $i @variant $n - $i */
                while ($i < $n) { $a->deposit(1); $i++; }
                return $i;
            }
            PHP, 'fill', $unknown];

        yield 'objects outside the frame keep their state' => [<<<'PHP'
            #[\PHPVerify\Requires('$n >= 0 && $n <= 1000 && $a->balance <= 1000 && $a !== $b')]
            #[\PHPVerify\Modifies('$a')]
            #[\PHPVerify\Ensures('$result === \PHPVerify\old($b->balance)')]
            function other(Account $a, Account $b, int $n): int
            {
                $i = 0;
                /** @invariant 0 <= $i && $i <= $n && $a->balance <= 1000 + $i @variant $n - $i */
                while ($i < $n) { $a->deposit(1); $i++; }
                return $b->balance();
            }
            PHP, 'other', $verified];

        yield 'an alias of a framed object may change' => [<<<'PHP'
            #[\PHPVerify\Requires('$n >= 0 && $n <= 1000 && $a->balance <= 1000')]
            #[\PHPVerify\Modifies('$a')]
            #[\PHPVerify\Ensures('$result === \PHPVerify\old($b->balance)')]
            function other(Account $a, Account $b, int $n): int
            {
                $i = 0;
                /** @invariant 0 <= $i && $i <= $n && $a->balance <= 1000 + $i @variant $n - $i */
                while ($i < $n) { $a->deposit(1); $i++; }
                return $b->balance();
            }
            PHP, 'other', $unknown];

        yield 'loop changing an undeclared object' => [<<<'PHP'
            #[\PHPVerify\Requires('$n >= 0 && $n <= 1000 && $a->balance <= 1000')]
            #[\PHPVerify\Ensures('true')]
            function sneak(Account $a, int $n): int
            {
                $i = 0;
                /** @invariant 0 <= $i && $i <= $n && $a->balance <= 1000 + $i @variant $n - $i */
                while ($i < $n) { $a->deposit(1); $i++; }
                return $i;
            }
            PHP, 'sneak', $unknown, 'Cannot establish frame condition.'];

        yield 'writing a new object in a loop' => [<<<'PHP'
            #[\PHPVerify\Requires('$n >= 0')]
            #[\PHPVerify\Ensures('$result === $n')]
            function count(int $n): int
            {
                $box = new Box();
                $box->v = 0;
                /** @invariant 0 <= $box->v && $box->v <= $n @variant $n - $box->v */
                while ($box->v < $n) { $box->v = $box->v + 1; }
                return $box->v;
            }
            PHP, 'count', $verified];

        yield 'identities are not assumed stable across iterations' => [<<<'PHP'
            #[\PHPVerify\Requires('$n >= 0')]
            #[\PHPVerify\Ensures('$result === 3')]
            function first(int $n): int
            {
                $first = new Box();
                $box = $first;
                /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
                for ($i = 0; $i < $n; $i++) { $box = new Box(); $box->v = 5; }
                return $first->v;
            }
            PHP, 'first', $unknown];

        yield 'initialized readonly properties survive a loop' => [<<<'PHP'
            #[\PHPVerify\Requires('$n >= 0')]
            #[\PHPVerify\Ensures('$result === 7')]
            function kept(int $n): int
            {
                $m = new Money(7);
                /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
                for ($i = 0; $i < $n; $i++) { $other = new Money($i); }
                return $m->amount;
            }
            PHP, 'kept', $verified];

        yield 'objects created in a loop are distinct from earlier ones' => [<<<'PHP'
            #[\PHPVerify\Requires('$n >= 1')]
            #[\PHPVerify\Ensures('$result === false')]
            function distinct(Box $p, int $n): bool
            {
                $box = new Box();
                /** @invariant 1 <= $i && $i <= $n && $box !== $p @variant $n - $i */
                for ($i = 1; $i < $n; $i++) { $box = new Box(); }
                return $box === $p;
            }
            PHP, 'distinct', $verified];

        yield 'loop on an unreachable path' => [<<<'PHP'
            #[\PHPVerify\Requires('$n >= 0')]
            #[\PHPVerify\Ensures('$result === 0')]
            function never(Account $a, int $n): int
            {
                if ($n !== $n) {
                    /** @invariant true @variant $n */
                    while ($n > 0) { $a->deposit(1); $n--; }
                }
                return 0;
            }
            PHP, 'never', $verified];
    }

    /**
     * Runs the verified deposit loop in PHP and checks its postcondition for several bounds.
     */
    public function testDepositLoopAgreesWithPhp(): void
    {
        $namespace = 'PHPVerifyLoopRun' . bin2hex(random_bytes(4));
        $classes = preg_replace('/#\[[^\n]*\]\n/', '', self::CLASSES) ?? self::fail('No classes.');
        // The class bodies are fixed test data; a fresh namespace keeps each run's classes distinct.
        eval("namespace {$namespace}; {$classes} function fill(Account \$a, int \$n): int { \$i = 0; while (\$i < \$n) { \$a->deposit(1); \$i++; } return \$i; }");
        $account = "\\{$namespace}\\Account";
        foreach ([0, 1, 5] as $n) {
            $a = new $account(10);
            ("\\{$namespace}\\fill")($a, $n);
            self::assertSame(10 + $n, $a->balance());
        }
        self::assertSame(VerificationStatus::Verified, $this->resultOf(self::CLASSES . "\n" . self::loops()->current()[0], 'fill')->status);
    }

    public function testLoopEffectsCanBeReplaced(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $heaps = new HeapScope(new class extends LoopHeapEffects {
            public function changes(Stmt $loop): bool
            {
                return false;
            }
        });
        $engine = new ExecutionEngine(new ExpressionCompiler(heaps: $heaps), variableTypes: new PhpDocVariableTypes());
        $contracts = new ContractExpressionCompiler(new MathematicalIntegerSemantics(), limits: $engine->limits(), functions: $engine->functions(), builtins: $engine->builtins(), heaps: $heaps);
        $verifier = new FunctionVerifier($parser, $solver, engine: $engine, contractCompiler: $contracts);
        $results = (new SourceVerifier($solver, $parser, $verifier))->verify('<?php ' . self::CLASSES . "\n" . self::loops()->current()[0]);
        $fill = array_values(array_filter($results, static fn (VerificationResult $result): bool => $result->name === 'fill'))[0];

        self::assertSame(VerificationStatus::Unknown, $fill->status);
        self::assertStringContainsString('object state changes in an iteration', $fill->message);
    }

    public function testIterationsMustStayWithinTheAbstraction(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $heaps = new HeapScope(new class extends LoopHeapEffects {
            public function changes(Stmt $loop): bool
            {
                return true;
            }

            public function allocates(Stmt $loop): bool
            {
                return false;
            }
        });
        $engine = new ExecutionEngine(new ExpressionCompiler(heaps: $heaps), variableTypes: new PhpDocVariableTypes());
        $contracts = new ContractExpressionCompiler(new MathematicalIntegerSemantics(), limits: $engine->limits(), functions: $engine->functions(), builtins: $engine->builtins(), heaps: $heaps);
        $verifier = new FunctionVerifier($parser, $solver, engine: $engine, contractCompiler: $contracts);
        $source = self::CLASSES . <<<'PHP'

            #[\PHPVerify\Requires('$n >= 0')]
            #[\PHPVerify\Ensures('true')]
            function many(int $n): int
            {
                /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
                for ($i = 0; $i < $n; $i++) { $b = new Box(); }
                return 1;
            }
            PHP;
        $results = (new SourceVerifier($solver, $parser, $verifier))->verify('<?php ' . $source);
        $many = array_values(array_filter($results, static fn (VerificationResult $result): bool => $result->name === 'many'))[0];

        self::assertSame(VerificationStatus::Unknown, $many->status);
        self::assertStringContainsString('the loop head does not abstract', $many->message);
    }

    private function resultOf(string $source, string $function): VerificationResult
    {
        $results = (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3'), (new ParserFactory())->createForHostVersion()))->verify("<?php {$source}");
        $matching = array_values(array_filter($results, static fn (VerificationResult $result): bool => $result->name === $function));

        return $matching[count($matching) - 1] ?? self::fail("No result for {$function}.");
    }
}
