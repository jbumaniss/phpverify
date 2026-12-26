<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationStatus;

/**
 * Compares try, catch and finally with PHP for every combination of the ways their blocks complete.
 *
 * Each program runs in PHP first. The verifier must prove exactly the observed outcome: the returned value or thrown
 * class, and a trace of the executed blocks written to a local variable and to an object. The states PHP reaches at
 * the loop head become the loop invariant, so every iteration is compared as well.
 */
final class ExceptionComparisonTest extends TestCase
{
    /** Ways a block completes; the value of a return is read before any finally block runs. */
    private const array COMPLETIONS = [
        'end' => '',
        'return' => 'return $t;',
        'throw' => 'throw new \LogicException();',
        'break' => 'break;',
        'continue' => 'continue;',
    ];

    #[DataProvider('programs')]
    public function testOutcomeMatchesPhp(string $body): void
    {
        [$outcome, $trace, $heads] = $this->execute($body);
        $states = array_map(static fn (array $head): string => "\$i === {$head[0]} && \$t === {$head[1]}", $heads);
        $invariant = '$log->n === $t && (' . implode(' || ', $states) . ')';
        $observed = "\$log->n === {$trace}";

        if (is_int($outcome)) {
            self::assertSame(VerificationStatus::Verified, $this->verify($body, $invariant, "\$result === {$outcome} && {$observed}", null));
            self::assertNotSame(VerificationStatus::Verified, $this->verify($body, $invariant, "\$result !== {$outcome}", null));
            self::assertNotSame(VerificationStatus::Verified, $this->verify($body, $invariant, "\$log->n !== {$trace}", null));

            return;
        }

        self::assertSame(VerificationStatus::Verified, $this->verify($body, $invariant, 'false', [$outcome, $observed]));
        self::assertNotSame(VerificationStatus::Verified, $this->verify($body, $invariant, 'false', [$outcome, "\$log->n !== {$trace}"]));
        self::assertNotSame(VerificationStatus::Verified, $this->verify($body, $invariant, 'false', [\LengthException::class, 'true']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function programs(): iterable
    {
        $jumpless = array_diff_key(self::COMPLETIONS, ['break' => true, 'continue' => true]);
        $overriding = ['throw' => 'throw new \RuntimeException();'] + $jumpless;

        foreach (self::COMPLETIONS as $try => $tried) {
            $block = 'try { ' . self::mark(1) . $tried . ' }';
            foreach (self::COMPLETIONS as $catch => $caught) {
                $caught = $catch === 'throw' ? 'throw new \RuntimeException();' : $caught;
                $clause = ' catch (\LogicException $e) { ' . self::mark(2) . $caught . ' }';
                yield "{$try}, catch {$catch}" => [$block . $clause];
                foreach ($overriding as $finally => $final) {
                    yield "{$try}, catch {$catch}, finally {$finally}" => [$block . $clause . ' finally { ' . self::mark(3) . $final . ' }'];
                }
            }
            yield "{$try}, catch rethrow, finally end" => [$block . ' catch (\Exception $e) { ' . self::mark(2) . 'throw $e; } finally { ' . self::mark(3) . ' }'];
            yield "{$try}, catch another class, finally end" => [$block . ' catch (\RuntimeException $e) { ' . self::mark(2) . ' } finally { ' . self::mark(3) . ' }'];

            foreach ($overriding as $inner => $first) {
                foreach ($jumpless as $outer => $second) {
                    yield "{$try}, finally {$inner}, outer finally {$outer}" => ['try { ' . $block . ' finally { ' . self::mark(3) . $first . ' } ' . self::mark(4) . ' } finally { ' . self::mark(5) . $second . ' }'];
                }
                yield "{$try}, finally {$inner}, outer catch" => ['try { ' . $block . ' finally { ' . self::mark(3) . $first . ' } } catch (\LogicException) { ' . self::mark(4) . ' }'];
                yield "{$try}, try finally {$inner} inside finally" => [$block . ' finally { try { ' . self::mark(3) . ' } finally { ' . self::mark(4) . $first . ' } }'];
                yield "{$try}, caught {$inner} inside finally" => [$block . ' finally { try { ' . self::mark(3) . $first . ' } catch (\RuntimeException) { ' . self::mark(4) . ' } }'];
            }
        }
    }

    /**
     * Records that a block ran, in a local variable and in an object.
     *
     * @param int $digit Number of the block.
     * @return string PHP statements.
     */
    private static function mark(int $digit): string
    {
        return "\$t = \$t * 10 + {$digit}; \$log->n = \$t; ";
    }

    /**
     * Builds the function around a loop body running twice unless it ends earlier.
     *
     * @param string $body Try statement.
     * @param string $before Text before the loop.
     * @param string $condition Condition observing the loop head.
     * @return string Function declaration after its name.
     */
    private static function subject(string $body, string $before, string $condition): string
    {
        return "\$t = 0; \$i = 0; \$log->n = 0; {$before} while ({$condition}) { \$i++; {$body} " . self::mark(8) . '} ' . self::mark(9) . 'return -$t;';
    }

    /**
     * Runs the program in PHP.
     *
     * @param string $body Try statement.
     * @return array{int|class-string, int, list<array{int, int}>} Result or thrown class, final trace, and the states at the loop head.
     */
    private function execute(string $body): array
    {
        $log = new class () { public int $n = 0; };
        $heads = [];
        $observe = static function (int $i, int $t) use (&$heads): bool {
            $heads[] = [$i, $t];

            return $i < 2;
        };
        $function = eval('return static function (object $log, \Closure $observe): int { ' . self::subject($body, '', '$observe($i, $t)') . ' };');

        try {
            $outcome = $function($log, $observe);
        } catch (\LogicException | \RuntimeException $exception) {
            $outcome = $exception::class;
        }

        return [$outcome, $log->n, $heads];
    }

    /**
     * Verifies the program against one contract.
     *
     * @param string $body Try statement.
     * @param string $invariant Loop invariant.
     * @param string $ensures Postcondition.
     * @param array{class-string, string}|null $throws Permitted exception and its condition.
     * @return VerificationStatus Verification status.
     */
    private function verify(string $body, string $invariant, string $ensures, ?array $throws): VerificationStatus
    {
        $source = '<?php final class Log { public int $n = 0; } '
            . "#[\\PHPVerify\\Modifies('\$log->n')] #[\\PHPVerify\\Ensures('{$ensures}')] "
            . ($throws === null ? '' : "#[\\PHPVerify\\Throws(\\{$throws[0]}::class, ensures: '{$throws[1]}')] ")
            . 'function subject(Log $log): int { ' . self::subject($body, "/** @invariant {$invariant} @variant 2 - \$i */", '$i < 2') . ' }';
        $results = array_column((new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))->verify($source), null, 'name');

        return $results['subject']->status;
    }
}
