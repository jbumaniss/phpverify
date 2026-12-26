<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\TestCase;
use PHPVerify\Project\Data\SourceFileData;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Verifies files together and compares verified behaviour with what the running PHP version computes.
 */
abstract class ProjectTestCase extends TestCase
{
    /**
     * Verifies files together.
     *
     * @param array<string, string> $files Source by path.
     * @return array<string, VerificationResult> Results by qualified name.
     */
    protected function resultsOf(array $files): array
    {
        $verifier = new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3'));
        $results = [];
        foreach ($verifier->verifyProject(array_map(static fn (string $path, string $source): SourceFileData => new SourceFileData($path, $source), array_keys($files), $files)) as $file) {
            self::assertNull($file->error);
            foreach ($file->results as $result) {
                $results[($result->class === null ? '' : $result->class . '::') . $result->name] = $result;
            }
        }

        return $results;
    }

    /**
     * Requires the behaviour PHP shows for each input to be verified, and every single deviation from it to be disproved
     * or, where an exception is not declared or a loop is abstracted, not to be verified.
     *
     * @param string $namespace Namespace of the declarations, unique to them.
     * @param string $declarations Source the body uses.
     * @param string $type Type of the parameter `$x`.
     * @param string $returns Return type.
     * @param string $body Function body.
     * @param list<mixed> $inputs Values of `$x`.
     * @param string $doc Doc comment of the function.
     */
    protected function assertBehavesLikePhp(string $namespace, string $declarations, string $type, string $returns, string $body, array $inputs, string $doc = ''): void
    {
        $function = eval("declare(strict_types=1); namespace {$namespace}; return static function ({$type} \$x): {$returns} { {$body} };");
        $observed = array_map(static function (mixed $input) use ($function): array {
            try {
                return [null, $function($input)];
            } catch (\Throwable $exception) {
                return [$exception::class, null];
            }
        }, $inputs);
        $variants = [$observed];
        foreach ($observed as $index => [$exception, $value]) {
            $variants[] = array_replace($observed, [$index => [null, $exception === null ? self::different($value) : null, $exception !== null]]);
        }

        $source = "<?php namespace {$namespace}; {$declarations}";
        foreach ($variants as $index => $behaviour) {
            $source .= "\n{$doc} " . self::contractsFor($inputs, $behaviour) . " function f{$index}({$type} \$x): {$returns} { {$body} }";
        }
        $results = $this->resultsOf(['a' => $source]);
        self::assertSame(VerificationStatus::Verified, $results["{$namespace}\\f0"]->status, $results["{$namespace}\\f0"]->message . json_encode($observed, JSON_PARTIAL_OUTPUT_ON_ERROR));
        foreach (array_slice($variants, 1, null, true) as $index => $behaviour) {
            $result = $results["{$namespace}\\f{$index}"];
            $approximated = ($behaviour[$index - 1][2] ?? false) || str_contains($body, '@invariant');
            self::assertNotSame(VerificationStatus::Verified, $result->status);
            self::assertTrue($approximated || $result->status === VerificationStatus::Disproved, $result->message);
        }
    }

    /**
     * States a behaviour as contracts.
     *
     * @param list<mixed> $inputs Values of `$x`.
     * @param list<array{0: string|null, 1: mixed, 2?: bool}> $behaviour Thrown class and returned value per input, and whether to omit the exception.
     * @return string Attributes.
     */
    private static function contractsFor(array $inputs, array $behaviour): string
    {
        $ensures = $throws = $domain = [];
        foreach ($inputs as $index => $input) {
            [$exception, $value] = $behaviour[$index];
            $is = '$x === ' . var_export($input, true);
            $domain[] = "({$is})";
            if ($exception !== null) {
                $throws[$exception][] = "({$is})";
            } elseif (!($behaviour[$index][2] ?? false)) {
                $ensures[] = "(!({$is}) || \$result === " . var_export($value, true) . ')';
            }
        }
        $attributes = ['Requires(' . self::quoted(implode(' || ', $domain)) . ')', 'Ensures(' . self::quoted($ensures === [] ? 'true' : implode(' && ', $ensures)) . ')'];
        foreach ($throws as $class => $when) {
            $attributes[] = "Throws(\\{$class}::class, ensures: " . self::quoted(implode(' || ', $when)) . ')';
        }

        return implode(' ', array_map(static fn (string $attribute): string => "#[\\PHPVerify\\{$attribute}]", $attributes));
    }

    protected static function quoted(string $contract): string
    {
        return "'" . addcslashes($contract, "'\\") . "'";
    }

    private static function different(mixed $value): mixed
    {
        return match (true) {
            is_int($value) => $value + 1,
            is_bool($value) => !$value,
            is_string($value) => $value . 'x',
            is_array($value) => array_slice($value, 1),
            $value instanceof \UnitEnum => $value::cases()[$value === $value::cases()[0] ? 1 : 0],
            default => throw new \LogicException('No different value.'),
        };
    }
}
