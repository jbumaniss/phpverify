<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationStatus;

/**
 * Catch clauses, nested handlers and rethrown exceptions.
 */
final class ExceptionHandlingTest extends TestCase
{
    private const string SOURCE = <<<'PHP'
        final class Low extends \DomainException {}
        class Base extends \RuntimeException {}
        class Derived extends Base {}

        #[\PHPVerify\Ensures('$x > 0')]
        #[\PHPVerify\Throws(Low::class, ensures: '$x <= 0')]
        function positive(int $x): void { if ($x <= 0) { throw new Low(); } }

        #[\PHPVerify\Ensures('$x > 5')]
        #[\PHPVerify\Throws(\Exception::class)]
        function any(int $x): void { if ($x <= 0) { throw new Low(); } if ($x <= 5) { throw new Base(); } }

        final class Account
        {
            #[\PHPVerify\Ensures('$this->balance === $balance')]
            public function __construct(public int $balance) {}

            #[\PHPVerify\Modifies('$this->balance')]
            #[\PHPVerify\Ensures('$amount >= 0 && $this->balance === $amount')]
            #[\PHPVerify\Throws(Low::class, ensures: '$amount < 0 && $this->balance === -1')]
            public function reset(int $amount): void { $this->balance = -1; if ($amount < 0) { throw new Low(); } $this->balance = $amount; }
        }

        PHP;

    #[DataProvider('handlers')]
    public function testHandlers(string $attributes, string $body, VerificationStatus $expected, ?string $message = null): void
    {
        $source = '<?php ' . self::SOURCE . "{$attributes} function subject(int \$x): int { {$body} }";
        $results = array_column((new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))->verify($source), null, 'name');
        $result = $results['subject'];

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function handlers(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;
        $coverage = 'Cannot establish exception coverage.';
        $ensures = static fn (string $condition): string => "#[\\PHPVerify\\Ensures('{$condition}')]";
        $throws = static fn (string $class, string $condition = 'true'): string => "#[\\PHPVerify\\Throws({$class}::class, ensures: '{$condition}')] #[\\PHPVerify\\Ensures('true')]";

        yield 'caught exception' => [$ensures('$result === 1 && $x <= 0 || $result === 2 && $x > 0'), 'try { positive($x); } catch (Low $e) { return 1; } return 2;', $verified];
        yield 'wrong result of a clause' => [$ensures('$result === 2'), 'if ($x === 1) { throw new Low(); } try { throw new Low(); } catch (Low $e) { return 1; }', $unknown];
        yield 'wrong result of an exact clause' => [$ensures('$result === 2'), 'try { throw new Low(); } catch (Low $e) { return 1; }', VerificationStatus::Disproved];
        yield 'clause without a variable' => [$ensures('$result === 1'), 'try { throw new Low(); } catch (Low) { return 1; }', $verified];
        yield 'parent class' => [$ensures('$result === 1'), 'try { throw new Derived(); } catch (\RuntimeException) { return 1; }', $verified];
        yield 'Throwable' => [$ensures('$result === 1'), 'try { throw new \ValueError(); } catch (\Throwable) { return 1; }', $verified];
        yield 'an error is no exception' => [$ensures('true'), 'try { throw new \ValueError(); } catch (\Exception) { return 1; }', $unknown, $coverage];
        yield 'unrelated class' => [$ensures('true'), 'try { throw new Low(); } catch (Base) { return 1; }', $unknown, $coverage];
        yield 'subclass does not catch its parent' => [$ensures('true'), 'try { throw new Base(); } catch (Derived) { return 1; }', $unknown, $coverage];
        yield 'subclass may catch a declared parent' => [$ensures('$result === 2'), 'try { any($x); } catch (Derived) { return 1; } catch (\Throwable) { return 2; } return 2;', $unknown, 'callee contracts'];
        yield 'first matching clause' => [$ensures('$result === 1'), 'try { throw new Derived(); } catch (Base) { return 1; } catch (Derived) { return 2; }', $verified];
        yield 'several classes in a clause' => [$ensures('$result === 1'), 'try { throw new Derived(); } catch (Low | Base) { return 1; }', $verified];
        yield 'statements after the exception are skipped' => [$ensures('$result === 0'), '$y = 0; try { throw new Low(); $y = 1; } catch (Low) { } return $y;', $verified];
        yield 'assignments before the exception are kept' => [$ensures('$result === 1'), '$y = 0; try { $y = 1; throw new Low(); } catch (Low) { } return $y;', $verified];
        yield 'target of a throwing assignment is unchanged' => [$ensures('$result === 7'), '$y = 7; try { $a = new Account(0); $a->reset(-1); $y = 8; } catch (Low) { } return $y;', $verified];

        yield 'nested handler' => [$ensures('$result === 1'), 'try { try { throw new Low(); } catch (Base) { return 2; } } catch (Low) { return 1; }', $verified];
        yield 'exception thrown by a clause skips its siblings' => [$ensures('$result === 2'), 'try { try { throw new Low(); } catch (Low) { throw new Base(); } catch (Base) { return 1; } } catch (Base) { return 2; }', $verified];
        yield 'handler in a clause' => [$ensures('$result === 3'), 'try { throw new Low(); } catch (Low $e) { try { throw new Base(); } catch (Base) { return 3; } }', $verified];

        yield 'rethrown exception' => [$throws('Low', '$x <= 0'), 'try { positive($x); } catch (Low $e) { throw $e; } return 1;', $verified];
        yield 'rethrown undeclared exception' => [$ensures('true'), 'try { positive($x); } catch (Low $e) { throw $e; } return 1;', $unknown, $coverage];
        yield 'rethrown exception keeps the caught class' => [$throws('Base'), 'try { any($x); } catch (Base $e) { throw $e; } catch (\Exception) { return 0; } return 1;', $verified];
        yield 'rethrown exception is not narrowed further' => [$throws('Derived'), 'try { any($x); } catch (Base $e) { throw $e; } catch (\Exception) { return 0; } return 1;', $unknown, $coverage];
        yield 'rethrown exact exception behind a parent clause' => [$throws('Low'), 'try { throw new Low(); } catch (\Throwable $e) { throw $e; }', $verified];
        yield 'rethrown exception caught by its class only' => [$ensures('$result === 1'), 'try { try { throw new Low(); } catch (\Exception $e) { throw $e; } } catch (Base) { return 2; } catch (Low) { return 1; }', $verified];
        yield 'caught exception does not return in an outer handler' => [$ensures('$result !== 7'), 'try { try { any($x); } catch (Base) { return 0; } } catch (Base) { return 7; } catch (\Exception) { return 1; } return 2;', $verified];
        yield 'caught class stays excluded after rethrowing the others' => [$ensures('$result !== 7'), 'try { try { any($x); } catch (Base) { return 0; } catch (\Exception $e) { throw $e; } } catch (Derived) { return 7; } catch (\Exception) { return 1; } return 2;', $verified];
        yield 'previous exception' => [$throws('\LogicException', '$x <= 0'), "try { positive(\$x); } catch (Low \$e) { throw new \\LogicException('wrapped', 0, \$e); } return 1;", $verified];

        yield 'mutation is visible in a clause' => [$ensures('$result === -1'), '$a = new Account(5); try { $a->reset(-3); } catch (Low) { } return $a->balance;', $verified];
        yield 'mutation is not rolled back in a clause' => [$ensures('$result === 5'), '$a = new Account(5); try { $a->reset(-3); } catch (Low) { } return $a->balance;', $unknown];
        yield 'undefined variable is not caught' => [$ensures('$result === 5'), '$a = new Account(5); try { $a = $missing; } catch (\Throwable) { } return 5;', $unknown, 'Cannot establish variable initialization.'];

        yield 'break in a clause' => [$ensures('$result === 1'), '$i = 0; /** @invariant $i === 0 @variant 1 - $i */ while ($i < 1) { try { $i++; throw new Low(); } catch (Low) { break; } } return $i;', $verified];
        yield 'continue in a block' => [$ensures('$result === 3'), '$i = 0; /** @invariant 0 <= $i && $i <= 3 @variant 3 - $i */ while ($i < 3) { try { $i++; continue; } catch (Low) { return 9; } } return $i;', $verified];
        yield 'variables changed in clauses are havocked by loops' => [$ensures('$result === 0'), '$i = 0; $n = 0; /** @invariant 0 <= $i && $i <= 3 @variant 3 - $i */ while ($i < 3) { try { $i++; throw new Low(); } catch (Low) { $n = 1; } } return $n;', $unknown];
        yield 'variables changed by a thrown expression are havocked by loops' => [$ensures('$result === 0'), '$i = 0; $n = 0; /** @invariant 0 <= $i && $i <= 3 @variant 3 - $i */ while ($i < 3) { try { $i++; throw new Low(\'\', $n = 1); } catch (Low) { } } return $n;', $unknown, 'Postconditions do not follow from the loop invariants.'];
        yield 'exception held across iterations is not known' => [$throws('Low'), '$i = 0; $e = new Low(); /** @invariant 0 <= $i && $i <= 3 @variant 3 - $i */ while ($i < 3) { try { $i++; throw new Base(); } catch (Base $e) { } } throw $e;', $unknown, 'Cannot establish variable initialization.'];

        yield 'runtime error is not caught' => [$ensures('true'), 'try { return \intdiv(1, $x); } catch (\DivisionByZeroError) { return 0; }', $unknown, 'Cannot establish operation safety.'];
        yield 'unmet precondition is not caught' => [$ensures('true'), 'try { return \PHPVerify\Tests\missing($x); } catch (\Throwable) { return 0; }', $unknown];
        yield 'unsupported operation is not caught' => [$ensures('true'), 'try { echo $x; return 1; } catch (\Throwable) { return 0; }', $unknown, 'Unsupported statement'];
        yield 'unknown class in an unreachable clause' => [$ensures('true'), 'try { return 1; } catch (Missing) { return 0; }', $unknown, 'Unsupported exception class Missing'];
        yield 'unknown class behind a matching clause' => [$ensures('true'), 'try { throw new Low(); } catch (Low) { return 1; } catch (Missing) { return 0; }', $unknown, 'Unsupported exception class Missing'];
        yield 'interface in a clause' => [$ensures('true'), 'try { throw new Low(); } catch (\Stringable) { return 1; }', $unknown, 'Unsupported exception class'];
        yield 'type test of a caught exception' => [$ensures('true'), 'try { throw new Low(); } catch (\Exception $e) { if ($e instanceof Low) { return 1; } return 2; }', $unknown];
    }
}
