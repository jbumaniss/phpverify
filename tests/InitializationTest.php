<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\InitializationEnum;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\ExecutionEngine;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;
use PHPVerify\Analysis\Execution\VariableEffectsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\FunctionVerifier;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Initialization states of variables through branches, loops, calls, unset and custom handlers.
 */
final class InitializationTest extends TestCase
{
    public function testEntryStateKnowsOnlyParameters(): void
    {
        $state = SymbolicStateData::entry(['a' => new ExpressionData(SortEnum::Int, 'p_a')]);

        self::assertSame(InitializationEnum::Initialized, $state->initialization('a'));
        self::assertSame(InitializationEnum::Uninitialized, $state->initialization('b'));
    }

    public function testMissingBindingIsNotProofOfAbsence(): void
    {
        $state = new SymbolicStateData(SmtBuilder::true(), []);

        self::assertSame(InitializationEnum::Potential, $state->initialization('x'));
    }

    public function testUnsetEstablishesAbsenceInAnOpenState(): void
    {
        $state = (new SymbolicStateData(SmtBuilder::true(), ['x' => new ExpressionData(SortEnum::Int, '1')]))->withoutVariables(['x']);

        self::assertSame(InitializationEnum::Uninitialized, $state->initialization('x'));
        self::assertSame(InitializationEnum::Potential, $state->initialization('y'));
        self::assertSame(['x'], $state->listed());
    }

    public function testBindingAndPotentialReplaceEachOther(): void
    {
        $value = new ExpressionData(SortEnum::Int, '1');
        $state = SymbolicStateData::entry([])->withPotential(['x']);

        self::assertSame(InitializationEnum::Potential, $state->initialization('x'));
        self::assertSame(InitializationEnum::Initialized, $state->withVariable('x', $value)->initialization('x'));
        self::assertSame(InitializationEnum::Potential, $state->withVariable('x', $value)->withPotential(['x'])->initialization('x'));
        self::assertSame(InitializationEnum::Uninitialized, $state->withoutVariables(['x'])->initialization('x'));
        self::assertSame([], $state->withoutVariables(['x'])->listed());
    }

    /**
     * @param list<string> $expected Recorded states, one "name:state" entry per probed variable and path.
     */
    #[DataProvider('probes')]
    public function testStatesAtProgramPoints(string $source, array $expected): void
    {
        $probe = new \ArrayObject();
        $this->verifyWith($source, [new InitializationProbeHandler($probe)]);

        self::assertSame($expected, $probe->getArrayCopy());
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function probes(): iterable
    {
        yield 'parameters and unassigned locals at entry' => [self::fn('echo $a, $x; return 0;'), ['a:Initialized', 'x:Uninitialized']];
        yield 'each branch keeps its own state' => [self::fn('if ($a > 0) { $x = 1; } echo $x; return 0;'), ['x:Initialized', 'x:Uninitialized']];
        yield 'assigned in every branch' => [self::fn('if ($a > 0) { $x = 1; } else { $x = 2; } echo $x; return 0;'), ['x:Initialized', 'x:Initialized']];
        yield 'unset makes a variable uninitialized' => [self::fn('$x = 1; unset($x); echo $x; return 0;'), ['x:Uninitialized']];
        yield 'unset of a missing variable has no effect' => [self::fn('unset($x); echo $x; return 0;'), ['x:Uninitialized']];
        yield 'variable first assigned in a loop is potential at the head and after it' => [self::fn(<<<'PHP'
            $i = 0;
            /** @invariant $i >= 0 @variant 10 - $i */
            while ($i < 10) { echo $y; $y = 1; $i++; }
            echo $y;
            return 0;
            PHP), ['y:Potential', 'y:Potential']];
        yield 'variable assigned before a loop stays initialized' => [self::fn(<<<'PHP'
            $i = 0; $y = 0;
            /** @invariant $i >= 0 @variant 10 - $i */
            while ($i < 10) { echo $y; $y = 1; $i++; }
            echo $y;
            return 0;
            PHP), ['y:Initialized', 'y:Initialized']];
        yield 'variable the loop does not change keeps its state' => [self::fn(<<<'PHP'
            $i = 0;
            /** @invariant $i >= 0 @variant 10 - $i */
            while ($i < 10) { echo $z; $i++; }
            echo $z;
            return 0;
            PHP), ['z:Uninitialized', 'z:Uninitialized']];
        yield 'variable assigned in a nested loop is potential at the outer head' => [self::fn(<<<'PHP'
            $i = 0;
            /** @invariant $i >= 0 @variant 10 - $i */
            while ($i < 10) {
                echo $y;
                $j = 0;
                /** @invariant $j >= 0 @variant 10 - $j */
                while ($j < 10) { $y = $j; $j++; }
                $i++;
            }
            return 0;
            PHP), ['y:Potential']];
        yield 'break after assigning keeps the value on that exit' => [self::fn(<<<'PHP'
            $i = 0;
            /** @invariant $i >= 0 @variant 10 - $i */
            while ($i < 10) { $y = 1; if ($a > 0) { break; } $i++; }
            echo $y;
            return 0;
            PHP), ['y:Potential', 'y:Initialized']];
        yield 'calls keep the caller state' => [<<<'PHP'
            <?php
            #[\PHPVerify\Ensures('true')]
            function callee(int $c): int { return $c; }
            #[\PHPVerify\Ensures('true')]
            function caller(int $a): int { $y = callee($a); echo $y, $x, $a; return 0; }
            PHP, ['y:Initialized', 'x:Uninitialized', 'a:Initialized']];
    }

    #[DataProvider('outcomes')]
    public function testOutcomes(string $source, VerificationStatus $expected, ?string $message = null): void
    {
        $result = $this->verifyWith($source);

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * @return iterable<string, array{string, VerificationStatus, 2?: string}>
     */
    public static function outcomes(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;

        yield 'reading after unset' => [self::fn('$x = 1; unset($x); return $x;', '$result === 1'), $unknown, 'Cannot establish variable initialization.'];
        yield 'reassigning after unset' => [self::fn('$x = 1; unset($x, $y); $x = $a; return $x;', '$result === $a'), $verified];
        yield 'reading a variable first assigned in a loop at its head' => [self::fn(<<<'PHP'
            $i = 0;
            /** @invariant $i >= 0 @variant 10 - $i */
            while ($i < 10) { $r = $y; $y = 1; $i++; }
            return 0;
            PHP), $unknown, 'Cannot establish variable initialization.'];
        yield 'reading a loop-local variable after the loop' => [self::fn(<<<'PHP'
            $i = 0;
            /** @invariant $i >= 0 @variant 10 - $i */
            while ($i < 10) { $y = 1; $i++; }
            return $y;
            PHP), $unknown, 'Cannot establish variable initialization.'];
        yield 'unset inside a loop of a variable it declares' => [self::fn(<<<'PHP'
            $i = 0;
            /** @invariant $i >= 0 && $i <= 10 @variant 10 - $i */
            while ($i < 10) { $y = 1; unset($y); $i++; }
            return $i;
            PHP, '$result === 10'), $verified];
        yield 'unset of a non-local is unsupported' => [self::fn('unset($GLOBALS); return 0;'), $unknown, 'Unsupported statement: Stmt_Unset'];
    }

    public function testHandlerIntroducingAMisdeclaredVariableInALoopIsUnknown(): void
    {
        $source = self::fn(<<<'PHP'
            $i = 0;
            /** @invariant $i >= 0 && $i <= 10 @variant 10 - $i */
            while ($i < 10) { echo $y; $i++; }
            return $i;
            PHP, '$result === 10');

        $result = $this->verifyWith($source, [new IntroducingEchoHandler()]);

        self::assertSame(VerificationStatus::Unknown, $result->status, $result->message);
        self::assertStringContainsString('Unsupported loop: $y becomes definitely initialized in an iteration without being declared modified.', $result->message);
    }

    public function testHandlerDeclaringTheVariableItIntroducesIsVerified(): void
    {
        $source = self::fn(<<<'PHP'
            $i = 0;
            /** @invariant $i >= 0 && $i <= 10 @variant 10 - $i */
            while ($i < 10) { echo $y; $i++; }
            return $i;
            PHP, '$result === 10');

        $result = $this->verifyWith($source, [new DeclaredIntroducingEchoHandler()]);

        self::assertSame(VerificationStatus::Verified, $result->status, $result->message);
    }

    public function testHandlerReturningAnOpenStateInALoopIsUnknown(): void
    {
        $source = self::fn(<<<'PHP'
            $i = 0;
            /** @invariant $i >= 0 && $i <= 10 @variant 10 - $i */
            while ($i < 10) { echo $i; $i++; }
            return $i;
            PHP, '$result === 10');

        $result = $this->verifyWith($source, [new OpeningEchoHandler()]);

        self::assertSame(VerificationStatus::Unknown, $result->status, $result->message);
        self::assertStringContainsString('an iteration loses which variables are uninitialized', $result->message);
    }

    /**
     * @param string $body Function body over $a.
     * @param string|null $expected Expected return value; null when reading must raise an undefined-variable warning.
     */
    #[DataProvider('phpCases')]
    public function testModelAgreesWithPhp(string $body, ?int $expected, VerificationStatus $status): void
    {
        self::assertSame($expected, $this->execute($body));
        $postcondition = $expected === null ? 'true' : "\$result === {$expected}";
        self::assertSame($status, $this->verifyWith(self::fn($body, $postcondition))->status);
    }

    /**
     * @return iterable<string, array{string, int|null, VerificationStatus}>
     */
    public static function phpCases(): iterable
    {
        yield 'unset then read warns' => ['$x = 1; unset($x); return $x;', null, VerificationStatus::Unknown];
        yield 'unset then reassign' => ['$x = 1; unset($x); $x = 2; return $x;', 2, VerificationStatus::Verified];
        yield 'unset of a missing variable' => ['unset($x); return 3;', 3, VerificationStatus::Verified];
        yield 'branch-local variable read on the other branch warns' => ['if ($a > 100) { $x = 1; } return $x;', null, VerificationStatus::Unknown];
        yield 'loop-local variable read after zero iterations warns' => ['$i = 0; /** @invariant $i >= 0 @variant 0 - $i */ while ($i < 0) { $y = 1; $i++; } return $y;', null, VerificationStatus::Unknown];
    }

    /**
     * Runs a body in PHP with $a = 5, turning an undefined-variable warning into null.
     *
     * @param string $body Function body over $a.
     * @return int|null Returned value, or null when a warning was raised.
     */
    private function execute(string $body): ?int
    {
        $function = eval('return static function (int $a): int { ' . $body . ' };');
        set_error_handler(static fn (int $severity, string $message): never => throw new \ErrorException($message, 0, $severity));
        try {
            return $function(5);
        } catch (\ErrorException $warning) {
            self::assertStringContainsString('Undefined variable', $warning->getMessage());

            return null;
        } finally {
            restore_error_handler();
        }
    }

    private static function fn(string $body, string $ensures = 'true'): string
    {
        return "<?php\n#[\\PHPVerify\\Ensures('{$ensures}')]\nfunction subject(int \$a): int {\n{$body}\n}\n";
    }

    /**
     * @param list<StatementHandlerInterface> $prepend Handlers tried before the defaults.
     */
    private function verifyWith(string $source, array $prepend = []): VerificationResult
    {
        $defaults = (new class extends ExecutionEngine {
            public function defaults(): array
            {
                return $this->defaultHandlers();
            }
        })->defaults();
        $parser = (new ParserFactory())->createForHostVersion();
        $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $functions = new FunctionVerifier($parser, $solver, engine: new ExecutionEngine(handlers: [...$prepend, ...$defaults]));
        $results = (new SourceVerifier($solver, $parser, $functions))->verify($source);

        return $results[array_key_last($results)];
    }
}

/**
 * Test handler recording the initialization state of each variable named in an echo statement.
 */
final readonly class InitializationProbeHandler implements StatementHandlerInterface, VariableEffectsInterface
{
    /**
     * @param \ArrayObject<int, string> $probe Recorded "name:state" entries.
     */
    public function __construct(private \ArrayObject $probe) {}

    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Echo_;
    }

    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        foreach (self::names($statement) as $name) {
            $this->probe[] = "{$name}:{$state->initialization($name)->name}";
        }

        return [$state];
    }

    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        return [];
    }

    /**
     * @return list<string>
     */
    public static function names(Stmt $statement): array
    {
        $names = [];
        foreach ($statement instanceof Stmt\Echo_ ? $statement->exprs : [] as $expression) {
            if ($expression instanceof Expr\Variable && is_string($expression->name)) {
                $names[] = $expression->name;
            }
        }

        return $names;
    }
}

/**
 * Test handler treating `echo $v` as `$v = 0` while declaring that it changes nothing.
 */
class IntroducingEchoHandler implements StatementHandlerInterface, VariableEffectsInterface
{
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Echo_;
    }

    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        foreach (InitializationProbeHandler::names($statement) as $name) {
            $state = $state->withVariable($name, new ExpressionData(SortEnum::Int, '0'));
        }

        return [$state];
    }

    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        return [];
    }
}

/**
 * Test handler treating `echo $v` as `$v = 0` and declaring it.
 */
final class DeclaredIntroducingEchoHandler extends IntroducingEchoHandler
{
    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        return InitializationProbeHandler::names($statement);
    }
}

/**
 * Test handler that rebuilds the state without recording which variables are uninitialized.
 */
final class OpeningEchoHandler implements StatementHandlerInterface, VariableEffectsInterface
{
    public function supports(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Echo_;
    }

    public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
    {
        return [new SymbolicStateData($state->path, $state->variables)];
    }

    public function modifiedVariables(Stmt $statement, ExecutionContextInterface $context): array
    {
        return [];
    }
}
