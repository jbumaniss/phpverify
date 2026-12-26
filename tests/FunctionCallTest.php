<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\NodeFinder;
use PhpParser\Node\Stmt;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Execution\ExecutionEngine;
use PHPVerify\Analysis\Policy\AnalysisLimitsPolicy;
use PHPVerify\FunctionVerifier;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

final class FunctionCallTest extends TestCase
{
    private const string BOUNDED_SQUARE = <<<'PHP'
        #[\PHPVerify\Requires('$x >= 0 && $x <= 1000')]
        #[\PHPVerify\Ensures('$result >= 0 && $result <= 1000000')]
        function square(int $x): int { return $x * $x; }
        PHP;

    private const string POSITIVE_ONLY = <<<'PHP'
        #[\PHPVerify\Requires('$x > 0')]
        #[\PHPVerify\Ensures('$result === $x - 1')]
        function predecessor(int $x): int { return $x - 1; }
        PHP;

    #[DataProvider('cases')]
    public function testCalls(string $source, string $function, VerificationStatus $expected, ?string $message = null): void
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
    public static function cases(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;

        yield 'postcondition bounds the result against overflow' => [self::BOUNDED_SQUARE . <<<'PHP'
            #[\PHPVerify\Requires('$y >= 0 && $y <= 1000')]
            #[\PHPVerify\Ensures('$result >= 1 && $result <= 1000001')]
            function successorOfSquare(int $y): int { return square($y) + 1; }
            PHP, 'successorOfSquare', $verified];

        yield 'callee declared after its caller' => [<<<'PHP'
            #[\PHPVerify\Requires('$y > 0')]
            #[\PHPVerify\Ensures('$result === $y - 1')]
            function before(int $y): int { return predecessor($y); }
            PHP . self::POSITIVE_ONLY, 'before', $verified];

        yield 'nested calls' => [self::POSITIVE_ONLY . <<<'PHP'
            #[\PHPVerify\Requires('$y > 1')]
            #[\PHPVerify\Ensures('$result === $y - 2')]
            function twice(int $y): int { return predecessor(predecessor($y)); }
            PHP, 'twice', $verified];

        yield 'result assigned and reused' => [self::POSITIVE_ONLY . <<<'PHP'
            #[\PHPVerify\Requires('$y > 0 && $y < 1000')]
            #[\PHPVerify\Ensures('$result === 2 * $y - 2')]
            function doubled(int $y): int { $p = predecessor($y); return $p + $p; }
            PHP, 'doubled', $verified];

        yield 'call in a condition' => [self::POSITIVE_ONLY . <<<'PHP'
            #[\PHPVerify\Requires('$y > 0')]
            #[\PHPVerify\Ensures('$result === ($y === 1)')]
            function isOne(int $y): bool { if (predecessor($y) === 0) { return true; } return false; }
            PHP, 'isOne', $verified];

        yield 'argument with an increment' => [self::POSITIVE_ONLY . <<<'PHP'
            #[\PHPVerify\Requires('$y > 0 && $y < 100')]
            #[\PHPVerify\Ensures('$result === 2 * $y + 2')]
            function stepped(int $y): int { $z = predecessor($y++); return $z + $y + 2; }
            PHP, 'stepped', $verified];

        yield 'call statement establishes the precondition' => [<<<'PHP'
            #[\PHPVerify\Requires('$x >= 0')]
            #[\PHPVerify\Ensures('$result === true')]
            function check(int $x): bool { return true; }
            #[\PHPVerify\Requires('$y >= 0')]
            #[\PHPVerify\Ensures('$result === $y')]
            function checked(int $y): int { check($y); return $y; }
            PHP, 'checked', $verified];

        yield 'unqualified call of a declared namespaced function' => [<<<'PHP'
            namespace App;
            #[\PHPVerify\Requires('$x > -1000 && $x < 1000')]
            #[\PHPVerify\Ensures('$result === -$x')]
            function negate(int $x): int { return 0 - $x; }
            #[\PHPVerify\Requires('$y > 0 && $y < 1000')]
            #[\PHPVerify\Ensures('$result < 0')]
            function negative(int $y): int { return negate($y); }
            PHP, 'App\negative', $verified];

        yield 'static methods through self and the class name' => [<<<'PHP'
            namespace App;
            final class Stock {
                #[\PHPVerify\Requires('$quantity > 0 && $quantity <= $stock')]
                #[\PHPVerify\Ensures('$result === $stock - $quantity')]
                private static function take(int $stock, int $quantity): int { return $stock - $quantity; }
                #[\PHPVerify\Requires('$stock >= 2')]
                #[\PHPVerify\Ensures('$result === $stock - 2')]
                public static function takeTwo(int $stock): int { return self::take(Stock::take($stock, 1), 1); }
            }
            PHP, 'takeTwo', $verified];

        yield 'boolean parameters and results' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === ($a && $b)')]
            function both(bool $a, bool $b): bool { return $a && $b; }
            #[\PHPVerify\Ensures('$result === $c')]
            function same(bool $c): bool { return both($c, true); }
            PHP, 'same', $verified];

        yield 'precondition at its boundary' => [self::POSITIVE_ONLY . <<<'PHP'
            #[\PHPVerify\Requires('$y >= 1')]
            #[\PHPVerify\Ensures('$result >= 0')]
            function atBoundary(int $y): int { return predecessor($y); }
            PHP, 'atBoundary', $verified];

        yield 'precondition just below its boundary' => [self::POSITIVE_ONLY . <<<'PHP'
            #[\PHPVerify\Requires('$y >= 0')]
            #[\PHPVerify\Ensures('$result >= -1')]
            function belowBoundary(int $y): int { return predecessor($y); }
            PHP, 'belowBoundary', $unknown, 'Cannot establish callee precondition.'];

        yield 'precondition violated by a statement call' => [<<<'PHP'
            #[\PHPVerify\Requires('$x >= 0')]
            #[\PHPVerify\Ensures('$result === true')]
            function check(int $x): bool { return true; }
            #[\PHPVerify\Ensures('$result === $y')]
            function unchecked(int $y): int { check($y); return $y; }
            PHP, 'unchecked', $unknown, 'Cannot establish callee precondition.'];

        yield 'result domain allows the maximum' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result >= 0')]
            function natural(int $x): int { if ($x >= 0) { return $x; } return 0; }
            #[\PHPVerify\Ensures('$result >= 1')]
            function successor(int $y): int { return natural($y) + 1; }
            PHP, 'successor', $unknown, 'Cannot establish operation safety.'];

        yield 'result domain below the maximum' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result >= 0 && $result < 9223372036854775807')]
            function bounded(int $x): int { if ($x >= 0 && $x < 9223372036854775807) { return $x; } return 0; }
            #[\PHPVerify\Ensures('$result >= 1')]
            function successor(int $y): int { return bounded($y) + 1; }
            PHP, 'successor', $verified];

        yield 'result domain of a single call' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function anything(int $x): int { return $x; }
            #[\PHPVerify\Ensures('$result === true')]
            function representable(int $y): bool { return anything($y) <= 9223372036854775807; }
            PHP, 'representable', $verified];

        yield 'unsafe built-in call statement' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === $x')]
            function discarded(int $x): int { intdiv($x, 0); return $x; }
            PHP, 'discarded', $unknown, 'Cannot establish operation safety.'];

        yield 'postcondition not implied by a weak callee contract is never disproved' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result >= 0')]
            function five(int $x): int { return 5; }
            #[\PHPVerify\Ensures('$result === 5')]
            function useFive(int $y): int { return five($y); }
            PHP, 'useFive', $unknown, 'Postconditions do not follow from the callee contracts.'];

        yield 'repeated calls are independent abstractions' => [self::BOUNDED_SQUARE . <<<'PHP'
            #[\PHPVerify\Requires('$y >= 0 && $y <= 1000')]
            #[\PHPVerify\Ensures('$result === 0')]
            function difference(int $y): int { return square($y) - square($y); }
            PHP, 'difference', $unknown, 'Postconditions do not follow from the callee contracts.'];

        yield 'disproved callee' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result > $x')]
            function wrong(int $x): int { return $x; }
            #[\PHPVerify\Ensures('true')]
            function usesWrong(int $y): int { return wrong($y); }
            PHP, 'usesWrong', $unknown, 'relies on a contract that is not verified: wrong is disproved'];

        yield 'unknown callee' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === $x + 1')]
            function overflowing(int $x): int { return $x + 1; }
            #[\PHPVerify\Ensures('true')]
            function usesOverflowing(int $y): int { return overflowing($y); }
            PHP, 'usesOverflowing', $unknown, 'overflowing is unknown'];

        yield 'callee without contract' => [<<<'PHP'
            function plain(int $x): int { return $x; }
            #[\PHPVerify\Ensures('true')]
            function usesPlain(int $y): int { return plain($y); }
            PHP, 'usesPlain', $unknown, 'plain has no contract'];

        yield 'unknown function' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function usesMissing(int $y): int { return missing($y); }
            PHP, 'usesMissing', $unknown, 'Unsupported call to missing()'];

        yield 'direct recursion' => [<<<'PHP'
            #[\PHPVerify\Requires('$n >= 0 && $n < 10')]
            #[\PHPVerify\Ensures('$result >= 0')]
            function countdown(int $n): int { if ($n === 0) { return 0; } return countdown($n - 1); }
            PHP, 'countdown', $unknown, 'countdown is recursive or not yet verified'];

        yield 'mutual recursion' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function ping(int $n): bool { if ($n <= 0) { return true; } return pong($n - 1); }
            #[\PHPVerify\Ensures('true')]
            function pong(int $n): bool { if ($n <= 0) { return false; } return ping($n - 1); }
            PHP, 'ping', $unknown];

        yield 'callee with a reference parameter' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === $x')]
            function byReference(int &$x): int { return $x; }
            #[\PHPVerify\Ensures('true')]
            function usesReference(int $y): int { return byReference($y); }
            PHP, 'usesReference', $unknown, 'byReference is unknown'];

        yield 'callee with an unsupported default parameter' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === $x')]
            function defaulted(int $x = LIMIT): int { return $x; }
            #[\PHPVerify\Ensures('true')]
            function usesDefault(int $y): int { return defaulted($y); }
            PHP, 'usesDefault', $unknown, 'defaulted is unknown'];

        yield 'too few arguments' => [self::POSITIVE_ONLY . <<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function tooFew(int $y): int { return predecessor(); }
            PHP, 'tooFew', $unknown, 'must pass exactly 1 argument.'];

        yield 'extra arguments' => [self::POSITIVE_ONLY . <<<'PHP'
            #[\PHPVerify\Requires('$y > 0')]
            #[\PHPVerify\Ensures('true')]
            function tooMany(int $y): int { return predecessor($y, $y); }
            PHP, 'tooMany', $unknown, 'must pass exactly 1 argument.'];

        yield 'too few of several arguments' => [self::POSITIVE_ONLY . <<<'PHP'
            #[\PHPVerify\Ensures('$result === $a')]
            function first(int $a, int $b): int { return $a; }

            #[\PHPVerify\Ensures('true')]
            function tooFewOfTwo(int $y): int { return first($y); }
            PHP, 'tooFewOfTwo', $unknown, 'must pass exactly 2 arguments.'];

        yield 'unqualified built-in in a contract' => [<<<'PHP'
            #[\PHPVerify\Requires('$y > 0 && $y < 100')]
            #[\PHPVerify\Ensures('$result === abs($y)')]
            function unqualifiedBuiltin(int $y): int { return $y; }
            PHP, 'unqualifiedBuiltin', $unknown, 'Expr_FuncCall. Write \\abs(...) to call the built-in function.'];

        yield 'argument of another type' => [self::POSITIVE_ONLY . <<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function coerced(bool $flag): int { return predecessor($flag); }
            PHP, 'coerced', $unknown, 'passes a value of another type to $x'];

        yield 'named arguments' => [self::POSITIVE_ONLY . <<<'PHP'
            #[\PHPVerify\Requires('$y > 0')]
            #[\PHPVerify\Ensures('true')]
            function named(int $y): int { return predecessor(x: $y); }
            PHP, 'named', $unknown, 'Unsupported call to predecessor()'];

        yield 'unpacked arguments' => [self::POSITIVE_ONLY . <<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function unpacked(int $y): int { return predecessor(...[$y]); }
            PHP, 'unpacked', $unknown];

        yield 'first-class callable' => [self::POSITIVE_ONLY . <<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function firstClass(int $y): int { $f = predecessor(...); return $y; }
            PHP, 'firstClass', $unknown, 'Expr_FuncCall'];

        yield 'dynamic callee' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function dynamic(int $y): int { return $y(); }
            PHP, 'dynamic', $unknown, 'Unsupported call to Expr_FuncCall()'];

        yield 'call in the right operand of a short-circuit operator' => [self::POSITIVE_ONLY . <<<'PHP'
            #[\PHPVerify\Ensures('$result === $y > 0')]
            function guarded(int $y): bool { return $y > 0 && predecessor($y) >= 0; }
            PHP, 'guarded', $verified];

        yield 'call a short-circuit operator does not guard' => [self::POSITIVE_ONLY . <<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function unguarded(int $y): bool { return $y >= 0 && predecessor($y) >= 0; }
            PHP, 'unguarded', $unknown, 'precondition'];

        yield 'call in a contract' => [self::POSITIVE_ONLY . <<<'PHP'
            #[\PHPVerify\Requires('$y > 0')]
            #[\PHPVerify\Ensures('$result === predecessor($y)')]
            function contractCall(int $y): int { return $y - 1; }
            PHP, 'contractCall', $unknown, 'Unsupported call in an expression evaluated without side effects'];

        yield 'unqualified call falling back to a global function' => [<<<'PHP'
            namespace {
                #[\PHPVerify\Ensures('$result === $x')]
                function identity(int $x): int { return $x; }
            }
            namespace App {
                #[\PHPVerify\Ensures('true')]
                function usesGlobal(int $y): int { return identity($y); }
            }
            PHP, 'App\usesGlobal', $unknown, 'Unsupported call to identity()'];

        yield 'ambiguous duplicate declaration' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === $x')]
            function twin(int $x): int { return $x; }
            #[\PHPVerify\Ensures('true')]
            function usesTwin(int $y): int { return twin($y); }
            #[\PHPVerify\Ensures('$result === $x')]
            function twin(int $x): int { return $x; }
            PHP, 'usesTwin', $unknown, 'Unsupported call to twin()'];

        yield 'late static binding' => [<<<'PHP'
            class Base {
                #[\PHPVerify\Ensures('$result === $x')]
                public static function id(int $x): int { return $x; }
                #[\PHPVerify\Ensures('true')]
                public static function late(int $y): int { return static::id($y); }
            }
            PHP, 'late', $unknown, 'Unsupported call to static::id()'];

        yield 'inherited static method' => [<<<'PHP'
            class Base {
                #[\PHPVerify\Ensures('$result === $x')]
                public static function id(int $x): int { return $x; }
            }
            class Child extends Base {
                #[\PHPVerify\Ensures('true')]
                public static function viaChild(int $y): int { return Child::id($y); }
            }
            PHP, 'viaChild', $unknown, 'Unsupported call to Child::id()'];

        yield 'private static method of another class' => [<<<'PHP'
            class Vault {
                #[\PHPVerify\Ensures('$result === $x')]
                private static function secret(int $x): int { return $x; }
            }
            #[\PHPVerify\Ensures('true')]
            function intruder(int $y): int { return Vault::secret($y); }
            PHP, 'intruder', $unknown, 'Unsupported call to Vault::secret()'];

        yield 'instance method called statically' => [<<<'PHP'
            class Counter {
                #[\PHPVerify\Ensures('$result === $x')]
                public function id(int $x): int { return $x; }
                #[\PHPVerify\Ensures('true')]
                public static function wrongly(int $y): int { return Counter::id($y); }
            }
            PHP, 'wrongly', $unknown, 'Unsupported call to Counter::id()'];

        yield 'abs in program and contract' => [<<<'PHP'
            #[\PHPVerify\Requires('$x > -1000 && $x < 1000')]
            #[\PHPVerify\Ensures('$result === \abs($x) && $result >= 0')]
            function magnitude(int $x): int { return abs($x); }
            PHP, 'magnitude', $verified];

        yield 'abs of the minimum' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result >= 0')]
            function magnitude(int $x): int { return abs($x); }
            PHP, 'magnitude', $unknown, 'Cannot establish operation safety.'];

        yield 'min and max clamp' => [<<<'PHP'
            #[\PHPVerify\Requires('$low <= $high')]
            #[\PHPVerify\Ensures('$result >= $low && $result <= $high && $result === \max($low, \min($x, $high))')]
            function clamp(int $x, int $low, int $high): int { return max($low, min($x, $high)); }
            PHP, 'clamp', $verified];

        yield 'max of three' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result >= $a && $result >= $b && $result >= $c && ($result === $a || $result === $b || $result === $c)')]
            function largest(int $a, int $b, int $c): int { return max($a, $b, $c); }
            PHP, 'largest', $verified];

        yield 'min of booleans' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function smallest(bool $a, bool $b): bool { return min($a, $b); }
            PHP, 'smallest', $unknown, 'Expected Int, got Bool'];

        yield 'max with a single argument' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function single(int $a): int { return max($a); }
            PHP, 'single', $unknown, 'Unsupported call to max()'];
    }

    public function testCalleeIsReportedOnceAndInSourceOrder(): void
    {
        $results = $this->verify(<<<'PHP'
            #[\PHPVerify\Requires('$y > 0')]
            #[\PHPVerify\Ensures('$result === $y - 1')]
            function first(int $y): int { return predecessor($y); }
            PHP . self::POSITIVE_ONLY);

        self::assertSame(['first', 'predecessor'], array_map(static fn (VerificationResult $result): string => $result->name, $results));
        self::assertSame([VerificationStatus::Verified, VerificationStatus::Verified], array_map(static fn (VerificationResult $result): VerificationStatus => $result->status, $results));
    }

    public function testMutualRecursionLeavesEveryMemberUnknown(): void
    {
        $results = $this->verify(<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function ping(int $n): bool { if ($n <= 0) { return true; } return pong($n - 1); }
            #[\PHPVerify\Ensures('true')]
            function pong(int $n): bool { if ($n <= 0) { return false; } return ping($n - 1); }
            PHP);

        self::assertSame([VerificationStatus::Unknown, VerificationStatus::Unknown], array_map(static fn (VerificationResult $result): VerificationStatus => $result->status, $results));
    }

    public function testFunctionVerifierWithoutScopeLeavesCallsUnknown(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $nodes = $parser->parse('<?php ' . self::POSITIVE_ONLY . " #[\\PHPVerify\\Requires('\$y > 0')] #[\\PHPVerify\\Ensures('true')] function caller(int \$y): int { return predecessor(\$y); }") ?? [];
        $caller = (new NodeFinder())->findFirst($nodes, static fn ($node): bool => $node instanceof Stmt\Function_ && $node->name->toString() === 'caller');
        self::assertInstanceOf(Stmt\Function_::class, $caller);

        $result = (new FunctionVerifier($parser, $this->solver()))->verify($caller);

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('no callee contracts are available', $result->message);
    }

    public function testCallsSpendExplorationSteps(): void
    {
        $source = self::POSITIVE_ONLY . <<<'PHP'
            #[\PHPVerify\Requires('$y > 3')]
            #[\PHPVerify\Ensures('$result === $y - 3')]
            function thrice(int $y): int { return predecessor(predecessor(predecessor($y))); }
            PHP;
        $limited = static fn (int $steps): SourceVerifier => new SourceVerifier(
            $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3'),
            functions: new FunctionVerifier((new ParserFactory())->createForHostVersion(), $solver, engine: new ExecutionEngine(new ExpressionCompiler(limits: new AnalysisLimitsPolicy(steps: $steps)))),
        );

        $withinLimit = $this->named($limited(4)->verify("<?php {$source}"), 'thrice');
        $overLimit = $this->named($limited(3)->verify("<?php {$source}"), 'thrice');

        self::assertSame(VerificationStatus::Verified, $withinLimit->status, $withinLimit->message);
        self::assertSame(VerificationStatus::Unknown, $overLimit->status);
        self::assertStringContainsString('Control-flow exploration limit exceeded.', $overLimit->message);
    }

    /**
     * The caller is verified for the value PHP computes and never verified for another one.
     */
    #[DataProvider('executions')]
    public function testCallerAgreesWithPhp(string $callee, string $body, int $a, int $b): void
    {
        $namespace = 'PHPVerify\\Tests\\Executed\\N' . md5($callee . $body . $a . $b);
        $caller = "function caller(int \$a, int \$b): int { {$body} }";
        eval("namespace {$namespace}; {$callee} {$caller}");
        $outcome = ($namespace . '\\caller')($a, $b);
        $precondition = "\$a === {$a} && \$b === {$b}";
        $source = static fn (string $postcondition): string => "namespace App; {$callee} #[\\PHPVerify\\Requires('{$precondition}')] #[\\PHPVerify\\Ensures('{$postcondition}')] {$caller}";

        self::assertIsInt($outcome);
        self::assertSame(VerificationStatus::Verified, $this->resultOf($source("\$result === {$outcome}"), 'App\caller')->status);
        self::assertNotSame(VerificationStatus::Verified, $this->resultOf($source('$result !== ' . $outcome), 'App\caller')->status);
    }

    /**
     * @return iterable<string, array{string, string, int, int}>
     */
    public static function executions(): iterable
    {
        $difference = "#[\\PHPVerify\\Requires('\$x >= -1000 && \$x <= 1000 && \$y >= -1000 && \$y <= 1000')] #[\\PHPVerify\\Ensures('\$result === \$x - \$y')] function difference(int \$x, int \$y): int { return \$x - \$y; }";
        $sign = "#[\\PHPVerify\\Ensures('(\$x > 0 && \$result === 1) || (\$x === 0 && \$result === 0) || (\$x < 0 && \$result === -1)')] function sign(int \$x): int { if (\$x > 0) { return 1; } if (\$x < 0) { return -1; } return 0; }";

        yield 'argument order' => [$difference, 'return difference($a, $b);', 7, 3];
        yield 'swapped arguments' => [$difference, 'return difference($b, $a);', 7, 3];
        yield 'nested calls' => [$difference, 'return difference(difference($a, $b), $b);', 9, 2];
        yield 'arguments after an update' => [$difference, '$c = difference($a++, $b); return difference($c, $a);', 4, 1];
        yield 'negative sign' => [$sign, 'return sign($a - $b) * 10 + sign($b);', -5, 0];
        yield 'zero sign' => [$sign, 'return sign($a) + sign($b);', 0, 8];
    }

    /**
     * Verifies a source and returns the result of one declaration.
     *
     * @param string $source PHP source without the opening tag.
     * @param string $function Result name of the declaration.
     * @return VerificationResult Its result.
     */
    private function resultOf(string $source, string $function): VerificationResult
    {
        return $this->named($this->verify($source), $function);
    }

    /**
     * @param string $source PHP source without the opening tag.
     * @return list<VerificationResult> Results in source order.
     */
    private function verify(string $source): array
    {
        return (new SourceVerifier($this->solver()))->verify("<?php {$source}");
    }

    /**
     * @param list<VerificationResult> $results Results of one source.
     * @param string $function Result name.
     * @return VerificationResult First result of that name.
     */
    private function named(array $results, string $function): VerificationResult
    {
        foreach ($results as $result) {
            if ($result->name === $function) {
                return $result;
            }
        }

        self::fail("No result for {$function}.");
    }

    private function solver(): Z3Solver
    {
        return new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
    }
}
