<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\Node\Stmt;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Contract\Data\ContractsData;
use PHPVerify\Contract\Data\SignatureData;
use PHPVerify\Contract\SignatureReader;
use PHPVerify\FunctionVerifier;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\Verification\ContractCompatibility;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Final classes implementing interfaces declared in the source: implementations honour the interface contracts,
 * while calls through interface types stay unsupported.
 */
final class InterfaceTest extends TestCase
{
    private const string SHAPE = <<<'PHP'
        interface Shape
        {
            #[\PHPVerify\Requires('$factor >= 1 && $factor <= 100')]
            #[\PHPVerify\Modifies('$this')]
            #[\PHPVerify\Ensures('$result >= 0')]
            public function scale(int $factor): int;
        }
        PHP;

    #[DataProvider('implementations')]
    public function testImplementations(string $source, string $function, VerificationStatus $expected, ?string $message = null): void
    {
        $result = $this->resultOf(self::SHAPE . "\n" . $source, $function);

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function implementations(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;

        yield 'compatible implementation' => [<<<'PHP'
            final class Square implements Shape
            {
                private int $side = 1;
                #[\PHPVerify\Requires('$k >= 0 && $k <= 1000')]
                #[\PHPVerify\Modifies('$this->side')]
                #[\PHPVerify\Ensures('$result === $k')]
                public function scale(int $k): int { $this->side = $k; return $k; }
            }
            PHP, 'scale', $verified];

        yield 'stronger precondition' => [<<<'PHP'
            final class Square implements Shape
            {
                private int $side = 1;
                #[\PHPVerify\Requires('$k >= 2 && $k <= 100')]
                #[\PHPVerify\Modifies('$this')]
                #[\PHPVerify\Ensures('$result === $k')]
                public function scale(int $k): int { $this->side = $k; return $k; }
            }
            PHP, 'scale', $unknown, 'may require more or change more'];

        yield 'weaker postcondition' => [<<<'PHP'
            final class Square implements Shape
            {
                private int $side = 1;
                #[\PHPVerify\Requires('$k >= 1 && $k <= 100')]
                #[\PHPVerify\Modifies('$this')]
                #[\PHPVerify\Ensures('true')]
                public function scale(int $k): int { $this->side = $k; return 0 - $k; }
            }
            PHP, 'scale', $unknown, 'Cannot establish contract compatibility.'];

        yield 'postcondition needed only under the interface precondition' => [<<<'PHP'
            final class Square implements Shape
            {
                private int $side = 1;
                #[\PHPVerify\Requires('$k >= -100 && $k <= 100')]
                #[\PHPVerify\Modifies('$this')]
                #[\PHPVerify\Ensures('$result === $k')]
                public function scale(int $k): int { $this->side = $k; return $k; }
            }
            PHP, 'scale', $verified];

        yield 'wider modification targets' => [<<<'PHP'
            final class Box { public int $v = 0; }
            interface Absorber
            {
                #[\PHPVerify\Modifies('$this')]
                #[\PHPVerify\Ensures('true')]
                public function absorb(Box $b): int;
            }
            final class Sponge implements Absorber
            {
                private int $n = 0;
                #[\PHPVerify\Modifies('$this')]
                #[\PHPVerify\Modifies('$b')]
                #[\PHPVerify\Ensures('true')]
                public function absorb(Box $b): int { $b->v = 0; return 1; }
            }
            PHP, 'absorb', $unknown, 'may require more or change more'];

        yield 'narrower modification targets' => [<<<'PHP'
            final class Box { public int $v = 0; }
            interface Absorber
            {
                #[\PHPVerify\Modifies('$this')]
                #[\PHPVerify\Modifies('$b')]
                #[\PHPVerify\Ensures('true')]
                public function absorb(Box $b): int;
            }
            final class Sponge implements Absorber
            {
                private int $n = 0;
                #[\PHPVerify\Modifies('$b')]
                #[\PHPVerify\Ensures('true')]
                public function absorb(Box $b): int { $b->v = 0; return 1; }
            }
            PHP, 'absorb', $verified];

        yield 'implementation through an extended interface' => [<<<'PHP'
            interface Polygon extends Shape {}
            final class Square implements Polygon
            {
                private int $side = 1;
                #[\PHPVerify\Requires('$k >= 1 && $k <= 100')]
                #[\PHPVerify\Modifies('$this')]
                #[\PHPVerify\Ensures('true')]
                public function scale(int $k): int { return 0 - $k; }
            }
            PHP, 'scale', $unknown, 'Cannot establish contract compatibility.'];

        yield 'abstract methods are not verified on their own' => ['', 'scale', $unknown, 'Abstract method'];

        yield 'interface types stay unsupported' => [<<<'PHP'
            #[\PHPVerify\Modifies('$s')]
            #[\PHPVerify\Ensures('$result >= 0')]
            function grow(Shape $s): int { return $s->scale(2); }
            PHP, 'grow', $unknown, 'interface types are not supported'];

        yield 'calls bind statically to the final class' => [<<<'PHP'
            final class Square implements Shape
            {
                private int $side = 1;
                #[\PHPVerify\Requires('$k >= 0 && $k <= 1000')]
                #[\PHPVerify\Modifies('$this->side')]
                #[\PHPVerify\Ensures('$result === $k')]
                public function scale(int $k): int { $this->side = $k; return $k; }
            }
            #[\PHPVerify\Modifies('$s')]
            #[\PHPVerify\Ensures('$result === 0')]
            function shrink(Square $s): int { return $s->scale(0); }
            PHP, 'shrink', $verified];

        yield 'narrowed parameter type' => [<<<'PHP'
            interface Sized
            {
                #[\PHPVerify\Ensures('true')]
                public function size(?int $n): int;
            }
            final class Box implements Sized
            {
                #[\PHPVerify\Ensures('true')]
                public function size(int $n): int { return 1; }
            }
            PHP, 'size', $unknown, 'types must match'];

        yield 'parameter types must match' => [<<<'PHP'
            final class Square implements Shape
            {
                #[\PHPVerify\Ensures('true')]
                public function scale(string $k): int { return 1; }
            }
            PHP, 'scale', $unknown, 'types must match'];
    }

    /**
     * Runs a compatible implementation in PHP and checks the interface postcondition for calls the interface allows.
     */
    public function testImplementationAgreesWithPhp(): void
    {
        $namespace = 'PHPVerifyInterfaceRun' . bin2hex(random_bytes(4));
        $source = self::SHAPE . ' final class Square implements Shape { private int $side = 1; public function scale(int $k): int { $this->side = $k; return $k; } }';
        $plain = preg_replace('/#\[[^\n]*\]\n/', '', $source) ?? self::fail('No source.');
        // The declarations are fixed test data; a fresh namespace keeps each run's declarations distinct.
        eval("namespace {$namespace}; {$plain}");
        $square = "\\{$namespace}\\Square";
        foreach ([1, 50, 100] as $factor) {
            self::assertGreaterThanOrEqual(0, (new $square())->scale($factor));
        }
    }

    public function testCompatibilityCheckerCanBeReplaced(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $lenient = new readonly class ($parser, $solver) extends FunctionVerifier {
            protected function compatibility(SignatureReader $signatures): ContractCompatibility
            {
                $base = parent::compatibility($signatures);

                return new class ($base) extends ContractCompatibility {
                    public function __construct(private readonly ContractCompatibility $base)
                    {
                    }

                    public function entryConflict(Stmt\ClassMethod $abstract, SignatureData $implementation, ContractsData $contracts, HeapData $entry): string
                    {
                        return 'false';
                    }

                    public function returnViolation(Stmt\ClassMethod $abstract, SignatureData $implementation, \PHPVerify\Analysis\Data\ReturnPointData $return, HeapData $entry): string
                    {
                        return $this->base->returnViolation($abstract, $implementation, $return, $entry);
                    }
                };
            }
        };
        $source = '<?php ' . self::SHAPE . " final class Square implements Shape { private int \$side = 1; #[\\PHPVerify\\Requires('\$k >= 2 && \$k <= 100')] #[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('\$result === \$k')] public function scale(int \$k): int { return \$k; } }";
        $results = (new SourceVerifier($solver, $parser, $lenient))->verify($source);

        self::assertSame(VerificationStatus::Verified, $results[1]->status, $results[1]->message);
    }

    private function resultOf(string $source, string $function): VerificationResult
    {
        $results = (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3'), (new ParserFactory())->createForHostVersion()))->verify("<?php {$source}");
        $matching = array_values(array_filter($results, static fn (VerificationResult $result): bool => $result->name === $function));

        return $matching[count($matching) - 1] ?? self::fail("No result for {$function}.");
    }
}
