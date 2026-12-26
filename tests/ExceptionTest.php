<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Data\CallInstanceData;
use PHPVerify\Analysis\Data\CompletionData;
use PHPVerify\Analysis\Data\ExecutionResultData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\ExecutionContextInterface;
use PHPVerify\Analysis\Execution\ExecutionEngine;
use PHPVerify\Analysis\Execution\StatementHandlerInterface;
use PHPVerify\Analysis\Type\ThrowableType;
use PHPVerify\Contract\ClassRegistry;
use PHPVerify\Contract\ThrowableRegistry;
use PHPVerify\FunctionVerifier;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationStatus;

/**
 * Throw statements, exceptional contracts and the obligations of functions that end by throwing.
 */
final class ExceptionTest extends TestCase
{
    private const string LOW = 'final class Low extends \DomainException {} class Base extends \RuntimeException {} class Derived extends Base {} ';

    private const string ACCOUNT = self::LOW . <<<'PHP'
        #[\PHPVerify\Invariant('$this->balance >= 0')]
        final class Account
        {
            #[\PHPVerify\Requires('$balance >= 0')]
            #[\PHPVerify\Ensures('$this->balance === $balance')]
            public function __construct(private int $balance) {}

            #[\PHPVerify\Ensures('$result === $this->balance')]
            public function balance(): int { return $this->balance; }

            #[\PHPVerify\Requires('$amount > 0')]
            #[\PHPVerify\Modifies('$this->balance')]
            #[\PHPVerify\Ensures('$this->balance === \PHPVerify\old($this->balance) - $amount')]
            #[\PHPVerify\Throws(Low::class, ensures: '$this->balance === \PHPVerify\old($this->balance) && $amount > $this->balance')]
            public function withdraw(int $amount): void
            {
                if ($amount > $this->balance) { throw new Low('Insufficient balance'); }
                $this->balance = $this->balance - $amount;
            }
        }
        PHP;

    #[DataProvider('throwing')]
    public function testThrowing(string $source, string $function, VerificationStatus $expected, ?string $message = null): void
    {
        $this->assertResult($source, $function, $expected, $message);
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function throwing(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;
        $disproved = VerificationStatus::Disproved;
        $guard = static fn (string $attributes, string $throw = 'throw new Low();'): string => self::LOW . $attributes . " #[\\PHPVerify\\Ensures('\$result === \$x && \$x > 0')] function guard(int \$x): int { if (\$x <= 0) { {$throw} } return \$x; }";
        $throws = static fn (string $class, string $ensures = 'true'): string => "#[\\PHPVerify\\Throws({$class}::class, ensures: '{$ensures}')]";

        yield 'permitted exception with its condition' => [$guard($throws('Low', '$x <= 0')), 'guard', $verified];
        yield 'permitted exception without a condition' => [$guard('#[\PHPVerify\Throws(Low::class)]'), 'guard', $verified];
        yield 'positional condition' => [$guard('#[\PHPVerify\Throws(Low::class, \'$x < 0\')]'), 'guard', $disproved];
        yield 'violated condition' => [$guard($throws('Low', '$x < 0')), 'guard', $disproved];
        yield 'undeclared exception' => [$guard(''), 'guard', $unknown, 'Cannot establish exception coverage.'];
        yield 'parent declared' => [$guard($throws('\LogicException')), 'guard', $verified];
        yield 'Throwable declared' => [$guard($throws('\Throwable')), 'guard', $verified];
        yield 'unrelated class declared' => [$guard($throws('\RuntimeException')), 'guard', $unknown, 'Cannot establish exception coverage.'];
        yield 'subclass declared' => [$guard($throws('Derived'), 'throw new Base();'), 'guard', $unknown, 'Cannot establish exception coverage.'];
        yield 'every overlapping condition holds' => [$guard($throws('\LogicException', '$x < 1') . $throws('Low', '$x <= 0')), 'guard', $verified];
        yield 'condition of the parent violated' => [$guard($throws('\LogicException', '$x < 0') . $throws('Low')), 'guard', $disproved];
        yield 'condition of the class violated behind its parent' => [$guard($throws('\LogicException') . $throws('Low', '$x < 0')), 'guard', $disproved];
        yield 'condition of a repeated class violated' => [$guard($throws('Low') . $throws('Low', '$x < 0')), 'guard', $disproved];
        yield 'condition of an unrelated class does not apply' => [$guard($throws('\RuntimeException', 'false') . $throws('Low')), 'guard', $verified];
        yield 'undefined condition' => [$guard($throws('Low', '\intdiv(1, $x) <= 0')), 'guard', $unknown, 'Cannot establish contract well-definedness.'];
        yield 'exception excluded by the precondition' => [$guard("#[\\PHPVerify\\Requires('\$x > 0')]"), 'guard', $verified];
        yield 'exception held by a variable' => [$guard($throws('Low'), '$e = new Low(); throw $e;'), 'guard', $verified];
        yield 'message, code and previous exception' => [$guard($throws('Low'), "\$p = new \\Exception('a' . 'b'); throw new Low('low', \$x, \$p);"), 'guard', $verified];

        yield 'postcondition does not cover exceptions' => [self::LOW . $throws('Low') . "#[\\PHPVerify\\Ensures('false')] function always(int \$x): void { throw new Low(); }", 'always', $verified];
        yield 'result in an exceptional condition' => [$guard($throws('Low', '$result === 1')), 'guard', $unknown, '$result'];
        yield 'unsafe operation in the exception' => [$guard($throws('Low'), "throw new Low('', \$x - 1);"), 'guard', $unknown, 'Cannot establish operation safety.'];

        yield 'unsupported operation is no exception' => [$guard($throws('\Throwable'), 'echo $x;'), 'guard', $unknown, 'Unsupported statement'];
        yield 'division by zero is no permitted exception' => [self::LOW . $throws('\Throwable') . "#[\\PHPVerify\\Ensures('true')] function divide(int \$x): int { return \\intdiv(1, \$x); }", 'divide', $unknown, 'Cannot establish operation safety.'];
        yield 'throw inside an expression' => [$guard($throws('Low', '$x <= 0'), '$y = $x > 0 ? $x : throw new Low();'), 'guard', $verified];
        yield 'throwing another value' => [$guard($throws('Low'), 'throw $x;'), 'guard', $unknown, 'Unsupported throw of Int'];
        yield 'integer message' => [$guard($throws('Low'), 'throw new Low(5);'), 'guard', $unknown, 'Expected String'];
        yield 'named exception argument' => [$guard($throws('Low'), 'throw new Low(code: 5);'), 'guard', $unknown, 'named and unpacked'];
        yield 'too many arguments' => [$guard($throws('Low'), "throw new Low('', 0, null, 1);"), 'guard', $unknown, 'Unsupported arguments of Low'];
        yield 'message access' => [$guard($throws('Low'), "\$e = new Low('a'); \$m = \$e->getMessage(); throw \$e;"), 'guard', $unknown];
        yield 'exception compared' => [$guard($throws('Low'), '$e = new Low(); if ($e === $e) { throw $e; }'), 'guard', $unknown, 'compared'];
        yield 'exception stored in an array' => [$guard($throws('Low'), '$e = [new Low()]; throw new Low();'), 'guard', $unknown];
        yield 'dynamic exception class' => [$guard($throws('Low'), '$c = "Low"; throw new $c();'), 'guard', $unknown];

        yield 'exception with a constructor' => ['class Own extends \Exception { public function __construct() {} } ' . $guard($throws('\Throwable'), 'throw new Own();'), 'guard', $unknown, 'exceptions declaring members'];
        yield 'exception with a property' => ['class Own extends \Exception { public int $x = 1; } ' . $guard($throws('\Throwable'), 'throw new Own();'), 'guard', $unknown, 'exceptions declaring members'];
        yield 'exception inheriting from one with members' => ['class Own extends \Exception { public int $x = 1; } class Sub extends Own {} ' . $guard($throws('\Throwable'), 'throw new Sub();'), 'guard', $unknown, 'exceptions declaring members'];
        yield 'exception implementing an interface' => ['interface Marker {} class Own extends \Exception implements Marker {} ' . $guard($throws('\Throwable'), 'throw new Own();'), 'guard', $unknown, 'implementing interfaces'];
        yield 'abstract exception' => ['abstract class Own extends \Exception {} ' . $guard($throws('\Throwable'), 'throw new Own();'), 'guard', $unknown, 'abstract'];
        yield 'undeclared exception class' => [$guard($throws('\Throwable'), 'throw new Missing();'), 'guard', $unknown];
        yield 'exception class declared twice' => ['class Own extends \Exception {} class Own extends \Exception {} ' . $guard($throws('\Throwable'), 'throw new Own();'), 'guard', $unknown];
        yield 'class inheriting from itself' => ['class One extends Two {} class Two extends One {} ' . $guard($throws('One')), 'guard', $unknown, 'Unsupported exception class One'];
        yield 'declared class that is no exception' => [$guard($throws('\stdClass')), 'guard', $unknown, 'Unsupported exception class'];
        yield 'permitted class given as a string' => [$guard("#[\\PHPVerify\\Throws('Low')]"), 'guard', $unknown, 'X::class'];
        yield 'unknown argument of Throws' => [$guard("#[\\PHPVerify\\Throws(Low::class, when: 'true')]"), 'guard', $unknown, 'X::class'];
        yield 'exceptional contract without a postcondition' => [self::LOW . $throws('Low') . 'function only(int $x): void { throw new Low(); }', 'only', $unknown, 'At least one postcondition'];
    }

    #[DataProvider('objectStates')]
    public function testObjectStateOfExceptions(string $body, string $attributes, VerificationStatus $expected, ?string $message = null): void
    {
        $source = str_replace('public function withdraw', 'public function other', self::ACCOUNT);
        $method = "#[\\PHPVerify\\Ensures('true')] {$attributes} public function subject(int \$x): void { {$body} }";

        $this->assertResult(substr($source, 0, (int) strrpos($source, '}')) . $method . '}', 'subject', $expected, $message);
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function objectStates(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;
        $modifies = "#[\\PHPVerify\\Modifies('\$this->balance')]";

        yield 'mutation is kept' => ['$this->balance = 7; throw new Low();', $modifies . "#[\\PHPVerify\\Throws(Low::class, ensures: '\$this->balance === 7')]", $verified];
        yield 'mutation is not rolled back' => ['$this->balance = $this->balance + 0; $this->balance = 7; throw new Low();', $modifies . "#[\\PHPVerify\\Throws(Low::class, ensures: '\$this->balance === \\PHPVerify\\old(\$this->balance)')]", $unknown, 'Postconditions do not follow'];
        yield 'undeclared mutation' => ['$this->balance = 7; throw new Low();', '#[\PHPVerify\Throws(Low::class)]', $unknown, 'Cannot establish frame condition.'];
        yield 'broken invariant' => ['$this->balance = -1; throw new Low();', $modifies . '#[\PHPVerify\Throws(Low::class)]', $unknown, 'Cannot establish class invariant.'];
        yield 'invariant restored before throwing' => ['$this->balance = -1; $this->balance = 1; throw new Low();', $modifies . '#[\PHPVerify\Throws(Low::class)]', $verified];
    }

    public function testMethodWithExceptionalContract(): void
    {
        $this->assertResult(self::ACCOUNT, 'withdraw', VerificationStatus::Verified);
        $this->assertResult(str_replace('$amount > $this->balance\')', '$amount < $this->balance\')', self::ACCOUNT), 'withdraw', VerificationStatus::Unknown);
    }

    #[DataProvider('constructors')]
    public function testThrowingConstructor(string $attributes, string $body, VerificationStatus $expected, ?string $message = null): void
    {
        $source = self::LOW . "#[\\PHPVerify\\Invariant('\$this->n > 0')] final class Positive { private int \$n; #[\\PHPVerify\\Ensures('\$this->n === \$n')] {$attributes} public function __construct(int \$n) { {$body} } }";

        $this->assertResult($source, '__construct', $expected, $message);
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function constructors(): iterable
    {
        $guard = 'if ($n <= 0) { throw new Low(); } $this->n = $n;';

        yield 'uninitialized object is discarded' => ["#[\\PHPVerify\\Throws(Low::class, ensures: '\$n <= 0')]", $guard, VerificationStatus::Verified];
        yield 'object breaking its invariant is discarded' => ['#[\PHPVerify\Throws(Low::class)]', '$this->n = $n; if ($n <= 0) { throw new Low(); }', VerificationStatus::Verified];
        yield 'undeclared exception' => ['', $guard, VerificationStatus::Unknown, 'Cannot establish exception coverage.'];
        yield 'discarded object in the condition' => ["#[\\PHPVerify\\Throws(Low::class, ensures: '\$this->n > 0')]", $guard, VerificationStatus::Unknown, '$this'];
    }

    #[DataProvider('calls')]
    public function testCallsThatMayThrow(string $source, string $function, VerificationStatus $expected, ?string $message = null): void
    {
        $this->assertResult($source, $function, $expected, $message);
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function calls(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;
        $positive = self::LOW . <<<'PHP'
            #[\PHPVerify\Ensures('$result === $x && $x > 0')]
            #[\PHPVerify\Throws(Low::class, ensures: '$x <= 0')]
            function positive(int $x): int { if ($x <= 0) { throw new Low(); } return $x; }

            PHP;
        $caller = static fn (string $attributes, string $body, string $ensures = 'true'): string => $positive . "{$attributes} #[\\PHPVerify\\Ensures('{$ensures}')] function caller(int \$x): int { {$body} }";
        $throws = static fn (string $class, string $ensures = 'true'): string => "#[\\PHPVerify\\Throws({$class}::class, ensures: '{$ensures}')]";

        yield 'declared by the caller' => [$caller($throws('Low', '$x <= 0'), 'return positive($x);', '$result > 0'), 'caller', $verified];
        yield 'declared by the caller as a parent' => [$caller($throws('\Exception', '$x < 1'), 'return positive($x);'), 'caller', $verified];
        yield 'undeclared by the caller' => [$caller('', 'return positive($x);'), 'caller', $unknown, 'Cannot establish exception coverage.'];
        yield 'excluded by the contract' => [$caller('', 'return positive(3);', '$result === 3'), 'caller', $verified];
        yield 'certain to throw' => [$caller($throws('Low'), 'return positive(-3);', 'false'), 'caller', $verified];
        yield 'condition not implied by the callee' => [$caller($throws('Low', '$x < 0'), 'return positive($x);'), 'caller', $unknown, 'callee contracts'];
        yield 'argument effects precede the exception' => [$caller("#[\\PHPVerify\\Requires('\$x < 9')]" . $throws('Low', '$x <= -1'), '$y = $x; $z = positive(++$y); return $z;', '$result === $x + 1'), 'caller', $verified];
        yield 'second call throws' => [$caller($throws('Low', '$x <= 1'), 'return positive($x) + positive($x - 1);') , 'caller', $unknown, 'Cannot establish operation safety.'];
        yield 'second call of bounded operands' => [$caller("#[\\PHPVerify\\Requires('\$x < 9 && \$x > -9')]" . $throws('Low', '$x <= 1'), 'return positive($x) + positive($x - 1);'), 'caller', $verified];
        yield 'call in a loop' => [$caller($throws('Low', '$x <= 0'), '/** @invariant 0 <= $i && $i <= 3 @variant 3 - $i */ for ($i = 0; $i < 3; $i++) { $y = positive($x); } return $i;', '$result === 3'), 'caller', $verified];
        yield 'undeclared call in a loop' => [$caller('', '/** @invariant 0 <= $i && $i <= 3 @variant 3 - $i */ for ($i = 0; $i < 3; $i++) { $y = positive($x); } return $i;'), 'caller', $unknown, 'Cannot establish exception coverage.'];

        $overlapping = self::LOW . $throws('\RuntimeException', '$x < 0') . $throws('Base', '$x < -1') . $throws('Derived', '$x < -2') . <<<'PHP'
            #[\PHPVerify\Ensures('$x >= 0')]
            function raise(int $x): void
            {
                if ($x < -2) { throw new Derived(); }
                if ($x < -1) { throw new Base(); }
                if ($x < 0) { throw new \OverflowException(); }
            }

            PHP;
        yield 'overlapping declarations of the callee' => [$overlapping . $throws('\RuntimeException', '$x < 0') . $throws('Base', '$x < -1') . $throws('Derived', '$x < -2') . "#[\\PHPVerify\\Ensures('true')] function caller(int \$x): void { raise(\$x); }", 'caller', $verified];
        yield 'overlapping declarations weaken for a parent' => [$overlapping . $throws('\RuntimeException', '$x < -1') . "#[\\PHPVerify\\Ensures('true')] function caller(int \$x): void { raise(\$x); }", 'caller', $unknown];

        yield 'exception through a method' => [self::extended("#[\\PHPVerify\\Throws(Low::class, ensures: '\$amount > \\PHPVerify\\old(\$this->balance)')]", '$this->withdraw($amount);'), 'subject', $verified];
        yield 'earlier mutation is kept' => [self::extended('#[\PHPVerify\Throws(Low::class)]', '$this->withdraw($amount); $this->withdraw($amount);'), 'subject', $verified];
        yield 'earlier mutation is not rolled back' => [self::extended("#[\\PHPVerify\\Throws(Low::class, ensures: '\$this->balance === \\PHPVerify\\old(\$this->balance)')]", '$this->withdraw($amount); $this->withdraw($amount);'), 'subject', $unknown, 'Postconditions do not follow'];
        yield 'invariant broken before a throwing call' => [self::extended('#[\PHPVerify\Throws(Low::class)]', '$this->balance = -1; $this->withdraw($amount);'), 'subject', $unknown, 'Cannot establish class invariant.'];
        yield 'frame of a throwing call' => [str_replace("#[\\PHPVerify\\Modifies('\$this->balance')] /* subject */", '', self::extended('#[\PHPVerify\Throws(Low::class)]', '$this->withdraw($amount);')), 'subject', $unknown, 'Cannot establish frame condition.'];

        $positiveObject = self::LOW . <<<'PHP'
            final class Log
            {
                public int $entries = 0;
            }

            final class Positive
            {
                #[\PHPVerify\Modifies('$log->entries')]
                #[\PHPVerify\Ensures('$this->n === $n && $n > 0 && $log->entries === 1')]
                #[\PHPVerify\Throws(Low::class, ensures: '$n <= 0 && $log->entries === 1')]
                public function __construct(public readonly int $n, Log $log) { $log->entries = 1; if ($n <= 0) { throw new Low(); } }
            }

            PHP;
        yield 'constructor throwing' => [$positiveObject . $throws('Low', '$x <= 0') . "#[\\PHPVerify\\Ensures('\$result === \$x')] function caller(int \$x): int { \$log = new Log(); \$p = new Positive(\$x, \$log); return \$p->n; }", 'caller', $verified];
        yield 'constructor throwing undeclared' => [$positiveObject . "#[\\PHPVerify\\Ensures('\$result === \$x')] function caller(int \$x): int { \$log = new Log(); \$p = new Positive(\$x, \$log); return \$p->n; }", 'caller', $unknown, 'Cannot establish exception coverage.'];
        yield 'constructor effects on existing objects are kept' => [$positiveObject . "#[\\PHPVerify\\Modifies('\$log->entries')]" . $throws('Low', '$log->entries === 1') . "#[\\PHPVerify\\Ensures('true')] function caller(int \$x, Log \$log): void { \$p = new Positive(\$x, \$log); }", 'caller', $verified];
        yield 'constructor effects on existing objects are not undone' => [$positiveObject . "#[\\PHPVerify\\Modifies('\$log->entries')]" . $throws('Low', '$log->entries === \PHPVerify\old($log->entries)') . "#[\\PHPVerify\\Ensures('true')] function caller(int \$x, Log \$log): void { \$p = new Positive(\$x, \$log); }", 'caller', $unknown];
        yield 'constructor effects outside the frame' => [$positiveObject . $throws('Low') . "#[\\PHPVerify\\Ensures('true')] function caller(int \$x, Log \$log): void { \$p = new Positive(\$x, \$log); }", 'caller', $unknown, 'Cannot establish frame condition.'];
    }

    /**
     * Adds a method `subject(int $amount)` to the account.
     *
     * @param string $attributes Exceptional contract.
     * @param string $body Method body.
     * @return string Source of the exceptions and the class.
     */
    private static function extended(string $attributes, string $body): string
    {
        return substr(self::ACCOUNT, 0, (int) strrpos(self::ACCOUNT, '}'))
            . "#[\\PHPVerify\\Requires('\$amount > 0')] #[\\PHPVerify\\Modifies('\$this->balance')] /* subject */ #[\\PHPVerify\\Ensures('true')] {$attributes} public function subject(int \$amount): void { {$body} } }";
    }

    #[DataProvider('interfaces')]
    public function testInterfaceContracts(string $permitted, VerificationStatus $expected): void
    {
        $source = self::LOW . "interface Source { #[\\PHPVerify\\Requires('\$x !== 5')] #[\\PHPVerify\\Ensures('true')] {$permitted} public function get(int \$x): int; }"
            . "final class Guarded implements Source { #[\\PHPVerify\\Ensures('true')] #[\\PHPVerify\\Throws(Low::class)] #[\\PHPVerify\\Throws(Base::class)] public function get(int \$x): int { if (\$x < 0) { throw new Low(); } if (\$x === 5) { throw new Base(); } return \$x; } }";

        $this->assertResult($source, 'get', $expected, $expected === VerificationStatus::Verified ? null : 'Cannot establish contract compatibility.');
    }

    /**
     * @return iterable<string, array{string, VerificationStatus}>
     */
    public static function interfaces(): iterable
    {
        yield 'permitted exception' => ['#[\PHPVerify\Throws(Low::class)]', VerificationStatus::Verified];
        yield 'permitted parent' => ["#[\\PHPVerify\\Throws(\\Exception::class, ensures: '\$x < 0')]", VerificationStatus::Verified];
        yield 'prohibited exception' => ['', VerificationStatus::Unknown];
        yield 'another exception permitted' => ['#[\PHPVerify\Throws(Base::class)]', VerificationStatus::Unknown];
        yield 'violated interface condition' => ["#[\\PHPVerify\\Throws(Low::class, ensures: '\$x < -1')]", VerificationStatus::Unknown];
    }

    public function testBuiltInExceptionsMatchPhp(): void
    {
        $registry = new class ([]) extends ThrowableRegistry {
            /** @return array<string, string> */
            public function table(): array { return $this->parents(); }
        };
        foreach ($registry->table() as $class => $parent) {
            $reflection = new \ReflectionClass($class);
            $parameters = array_map(static fn (\ReflectionParameter $parameter): string => (string) $parameter->getType(), $reflection->getConstructor()?->getParameters() ?? []);

            self::assertSame($parent, strtolower($reflection->getParentClass() === false ? 'Throwable' : $reflection->getParentClass()->getName()));
            self::assertSame(['string', 'int', '?Throwable'], $parameters, $class);
            self::assertTrue($reflection->isInstantiable());
            self::assertSame($reflection->isFinal(), $registry->isFinal($class));
        }
    }

    public function testMatchingNarrowsTheExceptionClass(): void
    {
        $registry = new ThrowableRegistry([]);
        $exception = ThrowableType::instanceOf('exception', $registry);
        $runtime = $exception->matching('runtimeexception') ?? self::fail('A runtime exception is an exception.');

        self::assertNull($runtime->matching('logicexception'));
        self::assertNull($runtime->without('exception'));
        self::assertSame($runtime, $runtime->matching('throwable'));

        $other = $exception->without('runtimeexception') ?? self::fail('Not every exception is a runtime exception.');
        self::assertNull($other->matching('runtimeexception'));
        self::assertNull($other->matching('rangeexception'));
        self::assertNotNull($other->matching('logicexception'));
        self::assertSame($other, $other->without('rangeexception'));

        $partial = $exception->without('rangeexception')?->matching('runtimeexception') ?? self::fail('Other runtime exceptions remain.');
        self::assertNull($partial->matching('rangeexception'));
        self::assertNotNull($partial->matching('overflowexception'));

        $exact = ThrowableType::exactly('runtimeexception', $registry);
        self::assertNull($exact->matching('rangeexception'));
        self::assertSame($exact, $exact->without('rangeexception'));
        self::assertNull($exact->without('exception'));
    }

    public function testCustomRegistrySupportsFurtherExceptions(): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $functions = new readonly class ($parser, $solver) extends FunctionVerifier {
            protected function classes(array $nodes): ClassRegistry
            {
                return new class ($nodes) extends ClassRegistry {
                    public function throwables(): ThrowableRegistry
                    {
                        return new class ([]) extends ThrowableRegistry {
                            protected function parents(): array
                            {
                                return [...parent::parents(), 'reflectionexception' => 'exception'];
                            }
                        };
                    }
                };
            }
        };
        $source = "<?php #[\\PHPVerify\\Ensures('\$result === 1')] function f(): int { try { throw new \\ReflectionException(); } catch (\\Exception) { return 1; } }";

        self::assertSame(VerificationStatus::Unknown, (new SourceVerifier($solver, $parser))->verify($source)[0]->status);
        self::assertSame(VerificationStatus::Verified, (new SourceVerifier($solver, $parser, $functions))->verify($source)[0]->status);
    }

    public function testExtensionsCannotOmitExceptions(): void
    {
        foreach ([ExecutionResultData::class => 'throws', CallInstanceData::class => 'exceptions'] as $class => $name) {
            $parameters = array_column((new \ReflectionMethod($class, '__construct'))->getParameters(), null, 'name');

            self::assertFalse($parameters[$name]->isOptional(), $class);
        }
    }

    public function testManyDeclarationsPermitOnlyMatchingExceptions(): void
    {
        $classes = implode(' ', array_map(static fn (int $n): string => "class Case{$n} extends \\RuntimeException {}", range(1, 20)));
        $throws = implode(' ', array_map(static fn (int $n): string => "#[\\PHPVerify\\Throws(Case{$n}::class)]", range(1, 20)));
        $source = "{$classes} #[\\PHPVerify\\Ensures('true')] {$throws} function subject(int \$x): void { throw new %s(); }";

        $this->assertResult(sprintf($source, 'Case20'), 'subject', VerificationStatus::Verified);
        $this->assertResult(sprintf($source, '\RuntimeException'), 'subject', VerificationStatus::Unknown, 'Cannot establish exception coverage.');
    }

    public function testCustomHandlerCompletesThroughEnclosingConstructs(): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $handler = new class () implements StatementHandlerInterface {
            public function supports(Stmt $statement): bool
            {
                return $statement instanceof Stmt\Echo_;
            }

            public function execute(Stmt $statement, SymbolicStateData $state, ExecutionContextInterface $context): array
            {
                $context->completions()->complete(CompletionData::throw($state, ThrowableType::exactly('runtimeexception', $context->throwables())));

                return [];
            }
        };
        $engine = new class ($handler) extends ExecutionEngine {
            public function __construct(private readonly StatementHandlerInterface $handler)
            {
                parent::__construct();
            }

            protected function defaultHandlers(): array
            {
                return [$this->handler, ...parent::defaultHandlers()];
            }
        };
        $source = "<?php #[\\PHPVerify\\Ensures('\$result === 2')] function f(): int { \$y = 0; try { echo 1; } catch (\\RuntimeException) { \$y = 1; } finally { \$y = \$y + 1; } return \$y; }";

        self::assertSame(VerificationStatus::Verified, (new SourceVerifier($solver, $parser, new FunctionVerifier($parser, $solver, engine: $engine)))->verify($source)[0]->status);
    }

    public function testRelativeExceptionNameIsUnsupported(): void
    {
        $this->expectException(UnsupportedException::class);

        (new ThrowableRegistry([]))->matchable(new Name('self'));
    }

    private function assertResult(string $source, string $function, VerificationStatus $expected, ?string $message = null): void
    {
        $results = array_column((new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))->verify('<?php ' . $source), null, 'name');
        $result = $results[$function] ?? self::fail("No result for {$function}.");

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }
}
