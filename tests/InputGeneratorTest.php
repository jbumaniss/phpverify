<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Contract\ContractReader;
use PHPVerify\FunctionVerifier;
use PHPVerify\Generation\Data\InputData;
use PHPVerify\Generation\Data\InputSelectionData;
use PHPVerify\Generation\Data\MaterialData;
use PHPVerify\Generation\GenerationSolver;
use PHPVerify\Generation\InputGenerator;
use PHPVerify\Generation\LiteralReader;
use PHPVerify\Generation\Policy\CandidateValuePolicy;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Generation\WitnessFinder;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\SolverResult;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\Verification\Data\ExplorationData;
use PHPVerify\VerificationStatus;

/**
 * Selection of concrete inputs from the symbolic paths of verified functions.
 */
final class InputGeneratorTest extends TestCase
{
    /**
     * @param list<string> $expected Inputs in order; a prefix of the selection.
     */
    #[DataProvider('selections')]
    public function testSelectsInputsInAFixedOrder(string $source, array $expected): void
    {
        $descriptions = array_map(static fn (InputData $input): string => $input->describe(), $this->select($source)->inputs);

        self::assertSame($expected, array_slice($descriptions, 0, count($expected)));
        self::assertSame(array_unique($descriptions), $descriptions);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function selections(): iterable
    {
        yield 'one input per path, then boundaries of each parameter in turn' => [
            '#[\PHPVerify\Requires(\'$q >= 0 && $s >= 0\')] #[\PHPVerify\Ensures(\'$result === $s - $q\')] #[\PHPVerify\Throws(\DomainException::class)] function f(int $q, int $s): int { if ($q > $s) { throw new \DomainException(); } return $s - $q; }',
            ['$q = 3, $s = 5', '$q = 3, $s = 0', '$q = 5, $s = 5', '$q = 3, $s = 3', '$q = 6, $s = 5', '$q = 3, $s = 4'],
        ];
        yield 'literals and their neighbours' => [
            '#[\PHPVerify\Ensures(\'$result === ($x >= 18)\')] function f(int $x): bool { return $x >= 18; }',
            ['$x = 3', '$x = 18', '$x = 19', '$x = 17', '$x = 0', '$x = 1', '$x = -1', '$x = \PHP_INT_MAX', '$x = \PHP_INT_MIN'],
        ];
        yield 'negative literals' => [
            '#[\PHPVerify\Ensures(\'true\')] function f(int $x): int { if ($x < -40) { return 1; } return 2; }',
            ['$x = -41', '$x = 3'],
        ];
        yield 'values no candidate has are searched' => [
            '#[\PHPVerify\Ensures(\'true\')] function f(int $x): int { if ($x % 1000 === 77 && $x > 5000) { return 1; } return 2; }',
            ['$x = 5077', '$x = 3'],
        ];
        yield 'negative values are searched too' => [
            '#[\PHPVerify\Requires(\'$x < -5000 && $x % 1000 === -77\')] #[\PHPVerify\Ensures(\'true\')] function f(int $x): int { return 1; }',
            ['$x = -5077'],
        ];
        yield 'dependent parameters' => [
            '#[\PHPVerify\Requires(\'$y === $x * 1000 + 7 && $x > 20\')] #[\PHPVerify\Ensures(\'true\')] function f(int $x, int $y): int { return 1; }',
            ['$x = 1000, $y = 1000007'],
        ];
        yield 'nullable inputs' => [
            '#[\PHPVerify\Ensures(\'true\')] function f(?int $x): int { return $x ?? 7; }',
            ['$x = 3', '$x = null', '$x = 7'],
        ];
        yield 'enum cases' => [
            'enum Suit { case Hearts; case Spades; case Clubs; } #[\PHPVerify\Ensures(\'true\')] function f(?Suit $s, bool $b): int { if ($b && $s === Suit::Clubs) { return 1; } return 2; }',
            ['$s = \Suit::Clubs, $b = true', '$s = \Suit::Hearts, $b = false', '$s = null, $b = true', '$s = \Suit::Hearts, $b = true', '$s = \Suit::Clubs, $b = false', '$s = \Suit::Spades, $b = true'],
        ];
        yield 'strings of the source and strings of the lengths it names' => [
            '#[\PHPVerify\Ensures(\'true\')] function f(string $s): int { if ($s === "vip") { return 1; } if (\strlen($s) > 3) { return 2; } return 3; }',
            ["\$s = 'vip'", "\$s = 'hello'", "\$s = 'abc'", "\$s = ''", "\$s = '0'", "\$s = ' '", "\$s = 'a'", "\$s = 'aa'", "\$s = 'aaa'", "\$s = 'aaaa'"],
        ];
        yield 'no parameters' => ['#[\PHPVerify\Ensures(\'$result === 1\')] function f(): int { return 1; }', ['']];
        yield 'exceptional paths of calls' => [
            'enum Rank: int { case Low = 1; case High = 40; } #[\PHPVerify\Ensures(\'true\')] #[\PHPVerify\Throws(\ValueError::class)] function f(int $x): Rank { return Rank::from($x); }',
            ['$x = 1', '$x = 3', '$x = 0'],
        ];
    }

    public function testEveryInputSatisfiesThePreconditionsInPhp(): void
    {
        $selection = $this->select('#[\PHPVerify\Requires(\'$x % 3 === 1 && ($y === null || ($y ?? 0) > $x) && $s !== ""\')] #[\PHPVerify\Ensures(\'true\')] function f(int $x, ?int $y, string $s): int { if ($y === null) { return 1; } return $s === "a" ? 2 : 3; }');

        self::assertGreaterThan(8, count($selection->inputs));
        foreach ($selection->inputs as $input) {
            ['x' => $x, 'y' => $y, 's' => $s] = array_map(static fn ($value): mixed => $value->value, $input->values);
            self::assertTrue($x % 3 === 1 && ($y === null || $y > $x) && $s !== '', $input->describe());
        }
    }

    public function testInfeasiblePathsGiveNoInputAndNoNote(): void
    {
        $selection = $this->select('#[\PHPVerify\Requires(\'$x > 0\')] #[\PHPVerify\Ensures(\'true\')] function f(int $x): int { if ($x === 0) { return 1; } return 2; }');

        self::assertSame([], $selection->notes);
        self::assertSame('return path 2', $selection->inputs[0]->purpose);
    }

    public function testPathsWithoutACandidateAreReported(): void
    {
        $selection = $this->select('#[\PHPVerify\Ensures(\'true\')] function f(string $s): int { if ($s . "!" === "zebra!") { return 1; } return 2; }');

        self::assertSame(['No input found for the return path 1.'], $selection->notes);
        self::assertSame("\$s = 'abc'", $selection->inputs[0]->describe());
    }

    public function testModelsOfTheSolverDoNotMatter(): void
    {
        $source = '#[\PHPVerify\Ensures(\'true\')] function f(int $x, ?string $s): int { if ($x % 1000 === 77) { return 1; } if ($s === "k") { return 2; } return 3; }';
        $silent = new class($this->solver()) implements Solver {
            public function __construct(private readonly Solver $solver) {}

            public function check(array $variables, string $formula): SolverResult
            {
                return new SolverResult($this->solver->check($variables, $formula)->status);
            }
        };

        self::assertEquals($this->select($source), $this->select($source, solver: $silent));
    }

    public function testLimitsStopGenerationAndKeepTheInputsFound(): void
    {
        $source = '#[\PHPVerify\Ensures(\'true\')] function f(int $x, int $y): int { return $x > $y ? 1 : 2; }';
        $calls = $this->select($source, new GenerationLimitsPolicy(solverCalls: 6));
        $inputs = $this->select($source, new GenerationLimitsPolicy(inputs: 4));

        self::assertGreaterThan(0, count($calls->inputs));
        self::assertLessThan(count($this->select($source)->inputs), count($calls->inputs));
        self::assertStringContainsString('limit of 6 solver queries', $calls->notes[0]);
        self::assertCount(4, $inputs->inputs);
        self::assertStringContainsString('limit of 4 inputs', $inputs->notes[0]);

        $paths = $this->select('#[\PHPVerify\Ensures(\'true\')] function f(int $x): int { if ($x > 3) { return 1; } return 2; }', new GenerationLimitsPolicy(inputs: 1));
        self::assertCount(1, $paths->inputs);
        self::assertStringContainsString('Further paths were not tried', $paths->notes[0]);
    }

    public function testUndecidedQueriesAreNeverTakenForInputs(): void
    {
        $undecided = new class implements Solver {
            public int $calls = 0;

            public function check(array $variables, string $formula): SolverResult
            {
                ++$this->calls;

                return new SolverResult(SolverStatus::Unknown, diagnostic: 'timeout');
            }
        };
        $selection = $this->select('#[\PHPVerify\Ensures(\'true\')] function f(int $x): int { return $x > 1 ? 1 : 2; }', new GenerationLimitsPolicy(undecided: 2), $undecided);

        self::assertSame([], $selection->inputs);
        self::assertStringContainsString('more than 2 queries undecided', implode(' ', $selection->notes));
        self::assertSame(3, $undecided->calls);
    }

    public function testParametersWithoutSupportedValuesAreRejected(): void
    {
        $this->expectException(UnsupportedException::class);
        $this->expectExceptionMessage('Inputs of type Box cannot be generated.');

        $this->select('final class Box { public int $n = 0; } #[\PHPVerify\Ensures(\'true\')] function f(Box $x): int { return 1; }');
    }

    public function testExplorationExposesTypedPaths(): void
    {
        [$exploration] = $this->explore('final class Missing extends \RuntimeException {} #[\PHPVerify\Ensures(\'$result === $x\')] #[\PHPVerify\Throws(\Exception::class)] #[\PHPVerify\Throws(\RuntimeException::class)] function f(int $x): int { if ($x < 0) { throw new Missing(); } return $x; }');

        self::assertCount(1, $exploration->returns);
        self::assertCount(1, $exploration->throws);
        self::assertSame('v_x', $exploration->returns[0]->point->value->term);
        self::assertNotNull($exploration->returns[0]->admitted);
        self::assertSame('v_result', $exploration->result?->term);
        self::assertSame('RuntimeException', $exploration->throws[0]->declared);
        self::assertSame([], $exploration->abstractions);
        self::assertArrayHasKey('v_result', $exploration->symbols);
    }

    /**
     * Selects inputs of the function `f` of a source, which must be verified.
     */
    private function select(string $source, GenerationLimitsPolicy $limits = new GenerationLimitsPolicy(), ?Solver $solver = null): InputSelectionData
    {
        [$exploration, $function, $contracts] = $this->explore($source);
        $bounded = new GenerationSolver($solver ?? $this->solver(), $limits);
        $candidates = new CandidateValuePolicy();

        return (new InputGenerator($bounded, $limits, $candidates, new WitnessFinder($bounded, $candidates)))
            ->generate($exploration, new MaterialData((new LiteralReader($contracts, $limits))->read($function)));
    }

    /**
     * @return array{ExplorationData, Stmt\Function_, ContractReader}
     */
    private function explore(string $source): array
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $nodes = array_values((new NodeTraverser(new NameResolver()))->traverse($parser->parse('<?php ' . $source) ?? []));
        $function = (new NodeFinder())->findFirst($nodes, static fn ($node): bool => $node instanceof Stmt\Function_ && $node->name->toString() === 'f');
        self::assertInstanceOf(Stmt\Function_::class, $function);
        $functions = new FunctionVerifier($parser, $this->solver());
        $scope = $functions->scope($nodes);
        $result = $functions->verify($function, $scope);
        self::assertSame(VerificationStatus::Verified, $result->status, $result->message);

        return [$functions->explore($function, $scope), $function, new ContractReader($parser)];
    }

    private function solver(): Solver
    {
        return new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
    }
}
