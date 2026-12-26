<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\TestCase;
use PHPVerify\Generation\Data\SkippedInputData;
use PHPVerify\Generation\Data\TestCaseData;
use PHPVerify\Generation\Data\TestPlanData;
use PHPVerify\Generation\PhpUnit\TestClassNamer;
use PHPVerify\Generation\PhpUnit\TestClassRenderer;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Generation\TestPlanner;
use PHPVerify\Project\Data\SourceFileData;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;

/**
 * Generates tests for a source and runs them with PHPUnit in a process of their own.
 */
abstract class GeneratedTestsTestCase extends TestCase
{
    private const string USES = 'use PHPVerify\{Requires, Ensures, Throws, Modifies, Invariant};';

    /**
     * Plans the tests of all declarations.
     *
     * @param string $source PHP code without opening tag, with the attributes imported.
     * @return array<string, TestPlanData> Plans by qualified name.
     */
    protected function plansOf(string $source, GenerationLimitsPolicy $limits = new GenerationLimitsPolicy(), ?Solver $solver = null): array
    {
        $verifier = new SourceVerifier($this->solver());
        $project = $verifier->verifiedProject([new SourceFileData('src/code.php', self::file($source))]);
        self::assertNull($project->files[0]->error);
        $planner = TestPlanner::create($verifier, $solver ?? $this->solver(), $limits);
        $plans = [];
        foreach ($project->files[0]->declarations as $declaration) {
            $plans[$declaration->result->declaration()] = $planner->plan($declaration, $project);
        }

        return $plans;
    }

    /**
     * Describes the established outcomes of a plan.
     *
     * @return array<string, string> Outcome by input.
     */
    protected static function outcomes(TestPlanData $plan): array
    {
        return array_column(array_map(static fn (TestCaseData $case): array => [$case->input->describe(), $case->expectation->describe()], $plan->cases), 1, 0);
    }

    /**
     * Lists the distinct reasons for which inputs were skipped.
     *
     * @return list<string> Reasons.
     */
    protected static function reasons(TestPlanData $plan): array
    {
        return array_values(array_unique(array_map(static fn (SkippedInputData $input): string => $input->reason, $plan->skipped)));
    }

    /**
     * Renders the test files of plans.
     *
     * @param array<string, TestPlanData> $plans Plans.
     * @return array<string, string> Content by path.
     */
    protected function render(array $plans, string $namespace = 'Generated'): array
    {
        $names = new TestClassNamer();
        $groups = [];
        foreach ($plans as $plan) {
            $groups[$names->name($plan->declaration)][] = $plan;
        }
        $files = array_filter(array_map(static fn (array $group) => (new TestClassRenderer($names))->render($group, $namespace, 'src/code.php'), $groups));

        return array_column($files, 'content', 'path');
    }

    /**
     * Runs rendered tests against an implementation.
     *
     * @param array<string, string> $files Content by path.
     * @param string $implementation PHP code without opening tag.
     * @return string Output of PHPUnit.
     */
    protected function execute(array $files, string $implementation): string
    {
        $directory = sys_get_temp_dir() . '/phpverify-generated-' . bin2hex(random_bytes(6));
        foreach (['code.php' => self::file($implementation), 'bootstrap.php' => '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . '; require __DIR__ . "/code.php";', ...array_combine(array_map(static fn (string $path): string => "tests/{$path}", array_keys($files)), $files)] as $path => $content) {
            if (!is_dir(dirname("{$directory}/{$path}"))) {
                mkdir(dirname("{$directory}/{$path}"), recursive: true);
            }
            file_put_contents("{$directory}/{$path}", $content);
        }
        try {
            exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, dirname(__DIR__) . '/vendor/bin/phpunit', '--no-configuration', '--do-not-cache-result', '--colors=never', '--fail-on-warning', '--fail-on-risky', '--fail-on-deprecation', '--bootstrap', "{$directory}/bootstrap.php", "{$directory}/tests"])) . ' 2>&1', $output);
        } finally {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                $entry->isDir() ? rmdir((string) $entry) : unlink((string) $entry);
            }
            rmdir($directory);
        }

        return implode("\n", $output);
    }

    /**
     * Requires generated tests to accept the verified source and to reject every deviating one.
     *
     * @param string $source Verified source.
     * @param array<string, string> $deviations Replacement by the text it replaces, each applied alone.
     * @return array<string, TestPlanData> Plans by qualified name.
     */
    protected function assertMeaningful(string $source, array $deviations): array
    {
        $plans = $this->plansOf($source);
        $files = $this->render($plans);
        $cases = array_sum(array_map(static fn (TestPlanData $plan): int => count($plan->cases), $plans));
        self::assertGreaterThan(0, $cases);
        self::assertStringContainsString("OK ({$cases} test", $this->execute($files, $source));
        foreach ($deviations as $original => $replacement) {
            self::assertSame(1, substr_count($source, $original), $original);
            $output = $this->execute($files, str_replace($original, $replacement, $source));
            self::assertMatchesRegularExpression("/Tests: {$cases}, Assertions: \\d+, .*(Failures|Errors): [1-9]/", $output, "{$original} -> {$replacement}\n{$output}");
        }

        return $plans;
    }

    /**
     * Creates the solver under test.
     */
    protected function solver(): Solver
    {
        return new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
    }

    /**
     * Completes a source file.
     */
    private static function file(string $source): string
    {
        return "<?php\ndeclare(strict_types=1);\n" . (preg_match('/^\s*namespace [^;]+;/', $source, $match) === 1 ? $match[0] . self::USES . substr($source, strlen($match[0])) : self::USES . $source);
    }
}
