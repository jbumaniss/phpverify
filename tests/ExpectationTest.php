<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Generation\Data\SkippedInputData;
use PHPVerify\Generation\Data\TestPlanData;
use PHPVerify\Generation\ModelReader;
use PHPVerify\Generation\PhpUnit\GeneratedFileMarker;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Generation\Value\ScalarValue;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\SolverResult;
use PHPVerify\Solver\SolverStatus;

require_once __DIR__ . '/GeneratedTestsTestCase.php';

/**
 * Established outcomes of concrete calls, and the PHPUnit tests written from them.
 */
final class ExpectationTest extends GeneratedTestsTestCase
{
    /**
     * @param array<string, string> $deviations
     */
    #[DataProvider('implementations')]
    public function testGeneratedTestsAcceptTheImplementationAndRejectDeviations(string $source, array $deviations): void
    {
        $this->assertMeaningful($source, $deviations);
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function implementations(): iterable
    {
        yield 'integers and exceptions' => [
            'namespace App; #[Requires(\'$q >= 0 && $s >= 0\')] #[Ensures(\'$q <= $s && $result === $s - $q\')] #[Throws(\DomainException::class, ensures: \'$q > $s\')] function reserve(int $q, int $s): int { if ($q > $s) { throw new \DomainException(); } return $s - $q; }',
            ['$q > $s) {' => '$q >= $s) {', 'return $s - $q;' => 'return $s - $q + 1;', 'throw new \DomainException();' => 'throw new \LogicException();', 'if ($q > $s)' => 'if ($q > $s + 1)', 'if ($q > $s) { throw' => 'if ($q === 0 || $q > $s) { throw'],
        ];
        yield 'boundaries of literals' => [
            '#[Ensures(\'$result === ($x >= 18)\')] function adult(int $x): bool { return $x >= 18; }',
            ['return $x >= 18' => 'return $x > 18', 'return $x >' => 'return $x + 1 >', '; }' => ' || $x === PHP_INT_MIN; }'],
        ];
        yield 'nullable values' => [
            '#[Ensures(\'$result === $x\')] function same(?int $x): ?int { return $x; }',
            ['return $x' => 'return $x ?? 0', 'return $x;' => 'return $x === 0 ? null : $x;'],
        ];
        yield 'strings of any bytes' => [
            'namespace A\B; #[Ensures(\'$result === $s . "\\\\\\\\\\n\\$\\xff\\"" . $n\')] function join_all(string $s, ?string $n): string { return $s . "\\\\\\n\\$\\xff\\"" . $n; }',
            ['\\xff\\"" . $n; }' => '\\xfe\\"" . $n; }', '" . $n; }' => '" . trim((string) $n); }', 'return $s .' => 'return rtrim($s) .'],
        ];
        yield 'enums' => [
            'namespace Cards; enum Suit: string { case Hearts = \'h\'; case Spades = \'s\'; '
            . '#[Ensures(\'$result === ($this === \Cards\Suit::Hearts)\')] public function red(): bool { return $this === self::Hearts; } '
            . '#[Ensures(\'$result->value === $s\')] #[Throws(\ValueError::class, ensures: \'$s !== "h" && $s !== "s"\')] public static function parse(string $s): self { return self::from($s); } } '
            . '#[Ensures(\'$result === \Cards\Suit::tryFrom($s)\')] function read(string $s): ?Suit { return Suit::tryFrom($s); }',
            ['return $this === self::Hearts' => 'return $this !== self::Hearts', 'return self::from($s)' => 'return self::from(strtolower($s) === "s" ? "h" : $s)', 'return self::from($s);' => 'return self::tryFrom($s) ?? self::Hearts;', 'return Suit::tryFrom($s)' => 'return Suit::from($s)'],
        ];
        yield 'no parameters' => [
            'final class K { #[Ensures(\'$result === 1\')] public static function one(): int { return 1; } #[Ensures(\'false\')] #[Throws(\LogicException::class)] public static function fail(): int { throw new \LogicException(); } }',
            ['return 1' => 'return 2', 'throw new \LogicException()' => 'throw new \RuntimeException()'],
        ];
        yield 'parameters named like the variables of the test, and defaults' => [
            '#[Requires(\'$expected > -100 && $expected < 100 && $subject > -100 && $subject < 100\')] #[Ensures(\'$result === $expected + $subject\')] function add(int $expected, int $subject = 2): int { return $expected + $subject; }',
            ['return $expected + $subject' => 'return $expected + 2'],
        ];
        yield 'receivers beside a parameter named subject' => [
            'enum Side { case Left; case Right; #[Ensures(\'$result === ($this === $subject)\')] public function is(self $subject): bool { return $this === $subject; } }',
            ['return $this === $subject' => 'return $this !== $subject'],
        ];
        yield 'methods of the same test name' => [
            'final class M { #[Ensures(\'$result === 1\')] public static function a_b(): int { return 1; } #[Ensures(\'$result === 2\')] public static function aB(): int { return 2; } }',
            ['return 1' => 'return 2', 'return 2' => 'return 1'],
        ];
        yield 'exceptions whose names differ only in the place of the separators' => [
            'namespace A; final class BC extends \RuntimeException {} namespace AB; final class C extends \RuntimeException {} namespace Shop; #[\PHPVerify\Ensures(\'$x > 0 && $x < 10 && $result === $x\')] #[\PHPVerify\Throws(\A\BC::class, ensures: \'$x <= 0\')] #[\PHPVerify\Throws(\AB\C::class, ensures: \'$x >= 10\')] function clash(int $x): int { if ($x <= 0) { throw new \A\BC(); } if ($x >= 10) { throw new \AB\C(); } return $x; }',
            ['throw new \A\BC()' => 'throw new \AB\C()', 'throw new \AB\C()' => 'throw new \A\BC()'],
        ];
        yield 'calls of verified functions' => [
            '#[Requires(\'$x < 100 && $x > -100\')] #[Ensures(\'$result === $x * 2\')] function twice(int $x): int { return $x + $x; } #[Requires(\'$x < 10 && $x > -10\')] #[Ensures(\'$result === $x * 4\')] function four(int $x): int { return twice(twice($x)); }',
            ['twice(twice($x))' => 'twice($x)'],
        ];
    }

    /**
     * @param list<string> $reasons
     */
    #[DataProvider('undetermined')]
    public function testUncertainOutcomesAreSkippedWithTheReason(string $source, array $reasons): void
    {
        $plan = $this->plansOf($source)['f'];

        self::assertSame([], self::outcomes($plan));
        self::assertNotSame([], $plan->skipped);
        self::assertSame($reasons, self::reasons($plan));
        self::assertSame([], $this->render(['f' => $plan]));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function undetermined(): iterable
    {
        yield 'the implementation determines more than its contract' => ['#[Ensures(\'$result > 0\')] function f(int $x): int { return 1; }', ['the contract does not determine the result']];
        yield 'nullable result left open' => ['#[Ensures(\'$x !== 5 || $result === null || true\')] function f(int $x): ?int { return null; }', ['the contract does not determine the result']];
        yield 'a callee contract leaves the result open' => ['#[Ensures(\'$result > 0\')] function g(): int { return 1; } #[Ensures(\'$result > 0\')] function f(): int { return g(); }', ['the contract does not determine the result']];
        yield 'a callee may return or throw' => ['#[Ensures(\'$result === 1\')] #[Throws(\LogicException::class)] function g(int $x): int { if ($x > 0) { throw new \LogicException(); } return 1; } #[Ensures(\'$result === 1\')] #[Throws(\LogicException::class)] function f(int $x): int { return g($x); }', ['the call may return or throw']];
        yield 'exceptions of several classes' => ['#[Ensures(\'false\')] #[Throws(\LogicException::class)] #[Throws(\RuntimeException::class)] function g(int $x): int { if ($x > 0) { throw new \LogicException(); } throw new \RuntimeException(); } #[Ensures(\'false\')] #[Throws(\LogicException::class)] #[Throws(\RuntimeException::class)] function f(int $x): int { return g($x); }', ['exceptions of several declared classes are possible']];
        yield 'exceptions PHP also raises for a missing function' => ['#[Ensures(\'false\')] #[Throws(\Error::class)] function f(int $x): int { throw new \Error(); }', ['the declared class Error also covers errors of the test itself']];
        yield 'nothing returned' => ['#[Ensures(\'true\')] function f(int $x): void { }', ['nothing is returned to compare']];
    }

    public function testOnlyTheInputsWithACertainOutcomeAreTested(): void
    {
        $plan = $this->plansOf('#[Ensures(\'$x < 0 || $result === 5\')] function f(int $x): int { return 5; }')['f'];

        self::assertSame(['$x = 3' => 'returns 5', '$x = 0' => 'returns 5', '$x = 1' => 'returns 5', '$x = 5' => 'returns 5', '$x = 6' => 'returns 5', '$x = 4' => 'returns 5', '$x = \PHP_INT_MAX' => 'returns 5'], self::outcomes($plan));
        self::assertSame(['the contract does not determine the result'], self::reasons($plan));
    }

    public function testUnverifiedAndInaccessibleDeclarationsAreReported(): void
    {
        $plans = $this->plansOf('#[Ensures(\'$result === 1\')] function wrong(): int { return 2; } final class A { #[Ensures(\'$result === 1\')] private static function hidden(): int { return 1; } #[Ensures(\'$result === 1\')] protected static function inner(): int { return 1; } }');

        $nested = $this->plansOf('if (true) { function outer(): void { #[Ensures(\'$result === 2\')] function nested(): int { return 2; } } }');
        self::assertSame(['Declarations inside another function exist only once it has run.'], $nested['nested']->notes);
        self::assertStringStartsWith('Not verified (disproved): ', $plans['wrong']->notes[0]);
        self::assertSame(['Only public methods can be called by a test.'], $plans['A::hidden']->notes);
        self::assertSame(['Only public methods can be called by a test.'], $plans['A::inner']->notes);
        self::assertSame([], $this->render($plans));
    }

    public function testProposalsOfTheSolverAreNotTrusted(): void
    {
        $lying = new class($this->solver()) implements Solver {
            public function __construct(private readonly Solver $solver) {}

            public function check(array $variables, string $formula): SolverResult
            {
                $result = $this->solver->check($variables, $formula);

                return $result->model === null ? $result : new SolverResult($result->status, '((g!value0 41))');
            }
        };
        $plan = $this->plansOf('#[Ensures(\'$result === 42\')] function f(): int { return 42; }', solver: $lying)['f'];

        self::assertSame([], $plan->cases);
        self::assertSame(['the contract does not determine the result'], self::reasons($plan));
    }

    public function testUndecidedOutcomesAreSkipped(): void
    {
        $forgetful = new class($this->solver()) implements Solver {
            public function __construct(private readonly Solver $solver) {}

            public function check(array $variables, string $formula): SolverResult
            {
                $result = $this->solver->check($variables, $formula);

                return $result->status === SolverStatus::Unsatisfiable ? new SolverResult(SolverStatus::Unknown) : $result;
            }
        };
        $plan = $this->plansOf('#[Ensures(\'$result === 42\')] function f(bool $b): int { return 42; }', solver: $forgetful)['f'];

        self::assertSame([], $plan->cases);
        self::assertSame(['the solver did not decide the outcome'], self::reasons($plan));
    }

    public function testPlansTellWhetherEverythingWasDecided(): void
    {
        $source = '#[Ensures(\'$result === 1\')] function sure(): int { return 1; } #[Ensures(\'$result > 0\')] function weak(): int { return 1; } #[Ensures(\'$result === 1\')] function wrong(): int { return 2; } final class C { public function __construct() {} } #[Ensures(\'$result === 1\')] function unbuilt(?C $c): int { return 1; } final class H { #[Ensures(\'$result === 1\')] private static function hidden(): int { return 1; } }';

        self::assertSame(
            ['sure' => true, 'weak' => true, 'wrong' => false, 'unbuilt' => false, 'H::hidden' => true],
            array_map(static fn (TestPlanData $plan): bool => $plan->decided, $this->plansOf($source)),
        );
        self::assertFalse($this->plansOf('#[Ensures(\'$result === $x\')] function f(int $x): int { return $x; }', new GenerationLimitsPolicy(solverCalls: 4))['f']->decided);
    }

    /**
     * @param list<string> $large Inputs that are not tried.
     */
    #[DataProvider('repetitions')]
    public function testLargeIntegersAreNotTriedWhereCodeRepeats(string $source, array $large): void
    {
        $plan = $this->plansOf($source, new GenerationLimitsPolicy(repetitions: 100))['f'];

        self::assertNotSame([], $plan->cases);
        self::assertSame($large, array_values(array_map(
            static fn (SkippedInputData $input): string => $input->input->describe(),
            array_filter($plan->skipped, static fn (SkippedInputData $input): bool => $input->reason === 'the code has a loop, which integers beyond 100 may repeat for too long'),
        )));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function repetitions(): iterable
    {
        $loop = '#[Ensures(\'$result === 0\')] function down(int $n): int { /** @invariant true @variant $n */ while ($n > 0) { $n = $n - 1; } return 0; } ';
        $limits = ['$x = \PHP_INT_MAX', '$x = \PHP_INT_MIN'];
        yield 'own loop' => [str_replace(['down(int $n)', '$n'], ['f(int $x)', '$x'], $loop), $limits];
        yield 'loop of a callee' => [$loop . '#[Ensures(\'$result === 0\')] function g(int $x): int { return down($x); } #[Ensures(\'$result === 0\')] function f(int $x): int { return g($x); }', $limits];
        yield 'loop of a constructor' => [$loop . 'final readonly class P { #[Ensures(\'$this->n === $n\')] public function __construct(public int $n) { down($n); } } #[Ensures(\'$result === 1\')] function f(P $x): int { return 1; }', ['$x = new \P(\PHP_INT_MAX)', '$x = new \P(\PHP_INT_MIN)']];
        yield 'elements of arrays' => ['/** @param list<int> $x */ #[Ensures(\'$result === 0\')] function f(array $x): int { $n = $x[0] ?? 0; /** @invariant true @variant $n */ while ($n > 0) { $n = $n - 1; } return 0; }', ['$x = [\PHP_INT_MAX]', '$x = [\PHP_INT_MIN]']];
        yield 'no loop' => ['#[Ensures(\'$result === $x\')] function f(int $x): int { return $x; }', []];
        yield 'loops over arrays only' => ['/** @param list<int> $x */ #[Ensures(\'$result === 0\')] function f(array $x): int { /** @invariant true */ foreach ($x as $v) { } return 0; }', []];
    }

    public function testRenderingIsReproducible(): void
    {
        $source = 'namespace App; enum E { case A; case B; } #[Ensures(\'$result === $x + 1\')] #[Requires(\'$x < 10\')] function f(int $x, E $e): int { return $x + 1; }';
        $files = $this->render($this->plansOf($source));

        self::assertSame($files, $this->render($this->plansOf($source)));
        self::assertSame(['App/FFunctionContractTest.php'], array_keys($files));
        self::assertStringContainsString("namespace Generated\\App;\n", $files['App/FFunctionContractTest.php']);
        self::assertStringContainsString('not a proof', $files['App/FFunctionContractTest.php']);
        self::assertStringNotContainsString("\nnamespace", $this->render($this->plansOf('#[Ensures(\'$result === 1\')] function f(): int { return 1; }'), '')['FFunctionContractTest.php']);
    }

    public function testMarkerRecognisesEdits(): void
    {
        $marker = new GeneratedFileMarker();
        $file = $marker->mark("echo 1;\n", 'src/a b.php', "Line\n\nOther");

        self::assertTrue($marker->isIntact($file));
        self::assertSame('src/a b.php', $marker->source($file));
        self::assertTrue($marker->isIntact(str_replace("\n", "\r\n", $file)));
        self::assertTrue($marker->isSame($file, str_replace("\n", "\r\n", $file)));
        self::assertFalse($marker->isIntact(str_replace('echo 1', 'echo 2', $file)));
        self::assertFalse($marker->isIntact(str_replace('a b.php', 'c.php', $file)));
        self::assertFalse($marker->isIntact($file . "\n"));
        self::assertNull($marker->source("<?php echo 1;\n"));
        self::assertFalse($marker->isIntact("<?php echo 1;\n"));
    }

    public function testModelsAreReadByType(): void
    {
        $reader = new ModelReader();
        $string = new ByteStringType();
        $bytes = implode('', array_map(chr(...), range(0, 255)));

        self::assertEquals(new ScalarValue(-3), $reader->read("((v_x 1)\n (g (- 3)))", 'g', SortEnum::Int));
        self::assertEquals(new ScalarValue(PHP_INT_MIN), $reader->read('((g (- 9223372036854775808)))', 'g', SortEnum::Int));
        self::assertNull($reader->read('((g 9223372036854775808))', 'g', SortEnum::Int));
        self::assertEquals(new ScalarValue(false), $reader->read('((g false))', 'g', SortEnum::Bool));
        self::assertEquals(new ScalarValue($bytes), $reader->read('((g ' . SmtBuilder::string($bytes) . '))', 'g', $string));
        self::assertEquals(new ScalarValue('a"(g 1)b'), $reader->read('((g "a""(g 1)b"))', 'g', $string));
        self::assertEquals(new ScalarValue("\x41"), $reader->read('((g "\u0041"))', 'g', $string));
        self::assertNull($reader->read('((g "\u{100}"))', 'g', $string));
        self::assertNull($reader->read('((g (f x)))', 'g', SortEnum::Int));
        self::assertNull($reader->read('', 'g', SortEnum::Int));
    }

    public function testValuesAreWrittenAsPhp(): void
    {
        foreach ([0, -5, PHP_INT_MIN, PHP_INT_MAX, true, false, null, '', "it's \\ \$x", "\0\n\$a{\$b}\\x41\"\xff", "a\n"] as $value) {
            self::assertSame($value, eval('namespace Some\Where; return ' . (new ScalarValue($value))->code() . ';'));
        }
    }
}
