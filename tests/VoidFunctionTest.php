<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationStatus;

/**
 * Functions returning no value: their normal completion, contracts and calls.
 */
final class VoidFunctionTest extends TestCase
{
    private const string COUNTER = <<<'PHP'
        final class Counter
        {
            private int $count = 0;

            #[\PHPVerify\Modifies('$this->count')]
            #[\PHPVerify\Ensures('$this->count === $value')]
            public function set(int $value): void { $this->count = $value; }

            #[\PHPVerify\Ensures('$result === $this->count')]
            public function count(): int { return $this->count; }
        }
        PHP;

    #[DataProvider('functions')]
    public function testVoidFunctions(string $source, string $function, VerificationStatus $expected, ?string $message = null): void
    {
        $results = array_column((new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))->verify('<?php ' . $source), null, 'name');
        $result = $results[$function] ?? self::fail("No result for {$function}.");

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function functions(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;

        yield 'reaching the end of the body' => [self::COUNTER, 'set', $verified];

        yield 'early return keeps the state' => [<<<'PHP'
            final class Counter
            {
                private int $count = 0;

                #[\PHPVerify\Modifies('$this->count')]
                #[\PHPVerify\Ensures('$value >= 0 || $this->count === \PHPVerify\old($this->count)')]
                #[\PHPVerify\Ensures('$value < 0 || $this->count === $value')]
                public function set(int $value): void { if ($value < 0) { return; } $this->count = $value; }
            }
            PHP, 'set', $verified];

        yield 'early return violating the postcondition' => ['#[\PHPVerify\Ensures(\'$x > 0\')] function check(int $x): void { if ($x < 5) { return; } }', 'check', VerificationStatus::Disproved];
        yield 'end of the body violating the postcondition' => ['#[\PHPVerify\Ensures(\'$x > 0\')] function check(int $x): void {}', 'check', VerificationStatus::Disproved];
        yield 'result in a postcondition' => ['#[\PHPVerify\Ensures(\'$result === null\')] function check(): void {}', 'check', $unknown, '$result'];
        yield 'returning null' => ['#[\PHPVerify\Ensures(\'true\')] function check(): void { return null; }', 'check', $unknown, 'void'];
        yield 'returning no value from a function that must' => ['#[\PHPVerify\Ensures(\'true\')] function check(): int { return; }', 'check', $unknown, 'return without a value'];
        yield 'nullable void' => ['#[\PHPVerify\Ensures(\'true\')] function check(): ?void {}', 'check', $unknown];

        yield 'calling a void method' => [self::COUNTER . <<<'PHP'
            #[\PHPVerify\Ensures('$result === 4')]
            function four(): int { $c = new Counter(); $c->set(4); return $c->count(); }
            PHP, 'four', $verified];

        yield 'void call as a null result' => [self::COUNTER . <<<'PHP'
            #[\PHPVerify\Ensures('$result === null')]
            function nothing(): ?int { $c = new Counter(); return $c->set(4); }
            PHP, 'nothing', $unknown, 'got void'];

        yield 'void call compared with null' => [self::COUNTER . <<<'PHP'
            #[\PHPVerify\Ensures('$result')]
            function compared(): bool { $c = new Counter(); $r = $c->set(4); return $r === null; }
            PHP, 'compared', $unknown, 'void'];

        yield 'a violation behind a void call is only a candidate' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function check(int $x): void {}
            #[\PHPVerify\Ensures('$result > 0')]
            function caller(int $x): int { check($x); return $x; }
            PHP, 'caller', $unknown, 'callee contracts'];

        yield 'void method honouring an interface contract' => [self::sink('$x > 0'), 'put', $verified];
        yield 'void method breaking an interface contract' => [self::sink('$x > 1'), 'put', $unknown, 'Cannot establish contract compatibility.'];
    }

    /**
     * Builds a void method implementing an interface method.
     *
     * @param string $ensures Interface postcondition.
     * @return string Class listed after its interface, so its result is the one reported for `put`.
     */
    private static function sink(string $ensures): string
    {
        return <<<PHP
            interface Sink { #[\\PHPVerify\\Requires('\$x > 0')] #[\\PHPVerify\\Ensures('{$ensures}')] public function put(int \$x): void; }
            final class Discard implements Sink { #[\\PHPVerify\\Ensures('true')] public function put(int \$x): void {} }
            PHP;
    }
}
