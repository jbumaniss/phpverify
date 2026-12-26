<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\TestCase;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Compares the analysis of a function body with what the running PHP version computes for a few inputs.
 *
 * The body receives `$x`, an object `$o` whose property `n` records effects as digits, and may call the functions of LIBRARY.
 */
abstract class PhpComparisonTestCase extends TestCase
{
    /** Verified helpers: step() records and returns its argument, half() requires an even one, risky() throws for negative ones, maybe() gives null for them. */
    private const string LIBRARY = <<<'PHP'
        final class Log
        {
            #[\PHPVerify\Ensures('$this->n === $n')]
            public function __construct(private int $n) {}
            #[\PHPVerify\Ensures('$result === $this->n')]
            public function value(): int { return $this->n; }
            #[\PHPVerify\Requires('$this->n < 1000 && $this->n > -1000 && $d >= 0 && $d < 10')]
            #[\PHPVerify\Modifies('$this->n')]
            #[\PHPVerify\Ensures('$this->n === \PHPVerify\old($this->n) * 10 + $d')]
            public function add(int $d): void { $this->n = $this->n * 10 + $d; }
        }
        final class Low extends \DomainException {}
        final class High extends \RuntimeException {}
        #[\PHPVerify\Requires('$o->n < 1000 && $o->n > -1000 && $d >= 0 && $d < 10')]
        #[\PHPVerify\Modifies('$o->n')]
        #[\PHPVerify\Ensures('$result === $v && $o->n === \PHPVerify\old($o->n) * 10 + $d')]
        function step(Log $o, int $d, int $v): int { $o->add($d); return $v; }
        #[\PHPVerify\Requires('$v > 0')]
        #[\PHPVerify\Ensures('$result === $v - 1')]
        function pred(int $v): int { return $v - 1; }
        #[\PHPVerify\Ensures('$result === $v && $v >= 0')]
        #[\PHPVerify\Throws(Low::class, ensures: '$v < 0')]
        function risky(int $v): int { if ($v < 0) { throw new Low(); } return $v; }
        #[\PHPVerify\Ensures('$v < 0 ? $result === null : $result === $v')]
        function maybe(int $v): ?int { if ($v < 0) { return null; } return $v; }
        PHP;

    /**
     * Requires the exact behaviour PHP shows to be verified and every single deviation from it not to be.
     *
     * @param string $body Function body.
     * @param string $type Type of `$x`.
     * @param list<mixed> $inputs Values of `$x`.
     * @param string $returns Return type.
     */
    protected function assertMatchesPhp(string $body, string $type = 'int', array $inputs = [-2, -1, 0, 1, 2, 3], string $returns = 'int'): void
    {
        $observed = array_map(fn (mixed $input): array => $this->observe($body, $type, $returns, $input), $inputs);
        $behaviours = ['subject' => $observed];
        foreach ($observed as $index => [$exception, $value, $recorded]) {
            $altered = [null, self::different($value), $exception === null ? $recorded : $recorded + 1];
            $behaviours["wrong{$index}"] = array_replace($observed, [$index => $altered]);
        }

        $results = $this->results('<?php ' . self::LIBRARY . implode("\n", array_map(
            static fn (string $name, array $behaviour): string => self::declaration($name, $body, $type, $returns, $inputs, $behaviour),
            array_keys($behaviours),
            $behaviours,
        )));
        self::assertSame(VerificationStatus::Verified, $results['subject']->status, $results['subject']->message . "\n" . json_encode($observed));
        foreach ($inputs as $index => $input) {
            self::assertNotSame(VerificationStatus::Verified, $results["wrong{$index}"]->status, 'Verified a wrong result for ' . var_export($input, true));
        }
    }

    /**
     * Declares a function whose contract states its behaviour for each input.
     *
     * @param string $name Function name.
     * @param string $body Function body.
     * @param string $type Type of `$x`.
     * @param string $returns Return type.
     * @param list<mixed> $inputs Values of `$x`.
     * @param list<array{string|null, mixed, int}> $behaviour Thrown class, returned value and recorded effects per input.
     * @return string Function with its contract.
     */
    private static function declaration(string $name, string $body, string $type, string $returns, array $inputs, array $behaviour): string
    {
        $cases = $domain = $thrown = [];
        foreach ($inputs as $index => $input) {
            [$exception, $value, $recorded] = $behaviour[$index];
            $is = '$x === ' . var_export($input, true);
            $domain[] = "({$is})";
            $cases[] = $exception === null
                ? "(!({$is}) || (\$result === " . var_export($value, true) . " && \$o->n === {$recorded}))"
                : "!({$is})";
            $thrown[$exception ?? ''][] = "({$is} && \$o->n === {$recorded})";
        }
        unset($thrown['']);

        $attributes = [
            'Requires(' . self::quoted('$o->n === 0 && (' . implode(' || ', $domain) . ')') . ')',
            "Modifies('\$o->n')",
            'Ensures(' . self::quoted(implode(' && ', $cases)) . ')',
        ];
        foreach ($thrown as $class => $when) {
            $attributes[] = "Throws(\\{$class}::class, ensures: " . self::quoted(implode(' || ', $when)) . ')';
        }

        return implode("\n", array_map(static fn (string $attribute): string => "#[\\PHPVerify\\{$attribute}]", $attributes))
            . "\nfunction {$name}({$type} \$x, Log \$o): {$returns} { {$body} }";
    }

    /**
     * Runs the body.
     *
     * @return array{string|null, mixed, int} Thrown class, returned value and recorded effects.
     */
    private function observe(string $body, string $type, string $returns, mixed $input): array
    {
        $namespace = 'PHPVerify\Tests\Observed';
        if (!function_exists($namespace . '\step')) {
            eval("namespace {$namespace}; " . self::LIBRARY);
        }

        $function = @eval("declare(strict_types=1); namespace {$namespace}; return static function ({$type} \$x, Log \$o): {$returns} { {$body} };");
        $log = new ("{$namespace}\\Log")(0);
        try {
            return [null, $function($input, $log), $log->value()];
        } catch (\Throwable $exception) {
            return [str_replace($namespace . '\\', '', $exception::class), null, $log->value()];
        }
    }

    /**
     * Verifies a source and returns the result of one function.
     */
    protected function verify(string $source, string $function): VerificationResult
    {
        return $this->results($source)[$function] ?? self::fail("No result for {$function}.");
    }

    /**
     * Verifies a source.
     *
     * @return array<string, VerificationResult> Results by function name.
     */
    private function results(string $source): array
    {
        return array_column((new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))->verify($source), null, 'name');
    }

    /**
     * Requires a body to give a status although PHP may define its behaviour.
     */
    protected function assertStatus(VerificationStatus $expected, string $message, string $body, string $ensures = 'true', string $parameters = 'int $x', string $returns = 'int'): void
    {
        $result = $this->verify('<?php ' . self::LIBRARY . '#[\PHPVerify\Ensures(' . self::quoted($ensures) . ")]\nfunction subject({$parameters}): {$returns} { {$body} }", 'subject');

        self::assertSame($expected, $result->status, $result->message);
        self::assertStringContainsString($message, $result->message);
    }

    private static function quoted(string $contract): string
    {
        return "'" . addcslashes($contract, "'\\") . "'";
    }

    private static function different(mixed $value): mixed
    {
        return match (true) {
            is_int($value) => $value + 1,
            is_bool($value) => !$value,
            is_string($value) => $value . 'x',
            default => 77,
        };
    }
}
