<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Generation\TestPlanner;
use PHPVerify\Runner\Data\GenerationReportData;
use PHPVerify\Runner\Data\GenerationRequestData;
use PHPVerify\Runner\Data\RunRequestData;
use PHPVerify\Runner\Data\TestFileReportData;
use PHPVerify\Runner\GenerationRunner;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\SolverResult;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;

/**
 * Generation of test files from source discovery to the report, and the protection of files people wrote.
 */
final class GenerationRunnerTest extends TestCase
{
    private const string STOCK = "<?php\nnamespace Shop;\nuse PHPVerify\\{Requires, Ensures, Throws};\nfinal class Stock {\n    #[Requires('\$q >= 0 && \$s >= 0')] #[Ensures('\$q <= \$s && \$result === \$s - \$q')] #[Throws(\\DomainException::class, ensures: '\$q > \$s')]\n    public static function reserve(int \$q, int \$s): int { if (\$q > \$s) { throw new \\DomainException(); } return \$s - \$q; }\n}\n";
    private const string FUNCTIONS = "<?php\nnamespace Shop;\n#[\\PHPVerify\\Ensures('\$result === (\$x >= 18)')]\nfunction is_adult(int \$x): bool { return \$x >= 18; }\n#[\\PHPVerify\\Ensures('\$result >= 0')]\nfunction weak(int \$x): int { return \$x > 0 ? 1 : 0; }\n";
    private const string CONFIGURATION = '{"paths": ["src"], "tests": {"path": "tests/Contracts", "namespace": "Shop\\\\Tests\\\\"}}';
    private const string STOCK_TEST = 'tests/Contracts/Shop/StockContractTest.php';
    private const string ADULT_TEST = 'tests/Contracts/Shop/IsAdultFunctionContractTest.php';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = str_replace('\\', '/', sys_get_temp_dir()) . '/phpverify-generation-' . bin2hex(random_bytes(6));
        $this->files(['src/Stock.php' => self::STOCK, 'src/functions.php' => self::FUNCTIONS, 'phpverify.json' => self::CONFIGURATION]);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir((string) $entry) : unlink((string) $entry);
        }
        rmdir($this->directory);
    }

    public function testFilesAreGeneratedOnceAndCheckedWithoutWriting(): void
    {
        self::assertSame([self::STOCK_TEST => 'missing', self::ADULT_TEST => 'missing'], $this->states($missing = $this->generate(check: true)));
        self::assertSame(1, $missing->exitCode());
        self::assertDirectoryDoesNotExist("{$this->directory}/tests");

        self::assertSame([self::STOCK_TEST => 'created', self::ADULT_TEST => 'created'], $this->states($created = $this->generate()));
        self::assertSame(0, $created->exitCode());
        $content = $this->read(self::STOCK_TEST);
        self::assertStringContainsString("namespace Shop\\Tests\\Shop;\n", $content);
        self::assertStringContainsString(' from src/Stock.php', $content);

        self::assertSame([self::STOCK_TEST => 'current', self::ADULT_TEST => 'current'], $this->states($this->generate()));
        self::assertSame(0, $this->generate(check: true)->exitCode());
        self::assertSame($content, $this->read(self::STOCK_TEST));
    }

    public function testChangedSourcesUpdateUnmodifiedFiles(): void
    {
        $this->generate();
        $this->files(['src/functions.php' => str_replace('18', '21', self::FUNCTIONS)]);

        self::assertSame('outdated', $this->states($outdated = $this->generate(check: true))[self::ADULT_TEST]);
        self::assertSame(1, $outdated->exitCode());
        self::assertStringNotContainsString('[21, true]', $this->read(self::ADULT_TEST));
        self::assertSame('updated', $this->states($this->generate())[self::ADULT_TEST]);
        self::assertStringContainsString('[21, true]', $this->read(self::ADULT_TEST));
    }

    #[DataProvider('protectedFiles')]
    public function testFilesPeopleWroteAreKeptUnlessNamed(string $state, \Closure $write): void
    {
        $this->generate();
        $written = $write($this->read(self::STOCK_TEST));
        $this->files([self::STOCK_TEST => $written]);

        foreach ([$this->generate(check: true), $this->generate(), $this->generate(overwrite: [self::ADULT_TEST])] as $report) {
            self::assertSame($state, $this->states($report)[self::STOCK_TEST]);
            self::assertSame(1, $report->exitCode());
            self::assertSame($written, $this->read(self::STOCK_TEST));
        }
        self::assertSame(['overwritten', 'current'], array_values($this->states($approved = $this->generate(overwrite: [self::STOCK_TEST]))));
        self::assertSame(0, $approved->exitCode());
        self::assertNotSame($written, $this->read(self::STOCK_TEST));
    }

    /**
     * @return iterable<string, array{string, \Closure(string): string}>
     */
    public static function protectedFiles(): iterable
    {
        yield 'edited' => ['edited', static fn (string $content): string => str_replace('[3, 5, 2]', '[3, 5, 2 + 0]', $content)];
        yield 'appended' => ['edited', static fn (string $content): string => "{$content}// mine\n"];
        yield 'handwritten' => ['foreign', static fn (): string => "<?php\n// mine\n"];
        yield 'empty' => ['foreign', static fn (): string => ''];
        yield 'marker removed' => ['foreign', static fn (string $content): string => str_replace('@phpverify-generated', '', $content)];
    }

    public function testObsoleteFilesAreReportedAndKept(): void
    {
        $this->generate();
        $this->files(['src/functions.php' => "<?php\n", 'tests/Contracts/HandwrittenTest.php' => "<?php\n"]);
        self::assertSame([self::STOCK_TEST => 'current', self::ADULT_TEST => 'obsolete'], $this->states($report = $this->generate()));
        self::assertSame(1, $report->exitCode());
        self::assertFileExists("{$this->directory}/" . self::ADULT_TEST);

        self::assertSame([self::STOCK_TEST => 'current'], $this->states($this->generate(paths: ['src/Stock.php'])), 'Nothing is known about sources outside the run.');
        unlink("{$this->directory}/src/functions.php");
        self::assertSame('obsolete', $this->states($this->generate(paths: ['src/Stock.php']))[self::ADULT_TEST]);
    }

    public function testTestsAreNotRemovedBecauseTheSolverWasUndecided(): void
    {
        $this->generate();
        $written = $this->read(self::STOCK_TEST);

        foreach ([true, false] as $check) {
            $report = $this->generate(check: $check, undecided: '3');
            self::assertSame([self::STOCK_TEST => 'retained', self::ADULT_TEST => 'retained'], $this->states($report));
            self::assertSame($check ? 1 : 0, $report->exitCode(), 'A check must not call tests current whose outcomes were not established.');
            self::assertSame($written, $this->read(self::STOCK_TEST));
        }
        self::assertSame(0, $this->generate(check: true)->exitCode());

        self::assertSame('overwritten', $this->states($this->generate(overwrite: [self::STOCK_TEST], undecided: '3'))[self::STOCK_TEST]);
        self::assertNotSame($written, $this->read(self::STOCK_TEST));
    }

    public function testFilesNeedApprovalWhereAnUpdateWouldAlsoRemoveUndecidedTests(): void
    {
        $source = "<?php\nnamespace Shop;\nfinal class Stock {\n    #[\\PHPVerify\\Ensures('\$result === 1')]\n    public static function one(): int { return 1; }\n    #[\\PHPVerify\\Ensures('\$result === \$x')]\n    public static function same(int \$x): int { return \$x; }\n}\n";
        $this->files(['src/Stock.php' => $source]);
        $this->generate();
        $written = $this->read(self::STOCK_TEST);

        foreach ([str_replace('1', '2', $source), str_replace('one()', 'first()', $source), str_replace(["    #[\\PHPVerify\\Ensures('\$result === 1')]\n", '    public static function one(): int { return 1; }'], '', $source)] as $changed) {
            $this->files(['src/Stock.php' => $changed]);
            foreach ([true, false] as $check) {
                $report = $this->generate(check: $check, undecided: '3');
                self::assertSame('undecided', $this->states($report)[self::STOCK_TEST]);
                self::assertSame(1, $report->exitCode());
                self::assertSame($written, $this->read(self::STOCK_TEST));
            }
        }
        self::assertSame('updated', $this->states($this->generate())[self::STOCK_TEST], 'Everything was decided.');
        self::assertStringNotContainsString('testOne', $this->read(self::STOCK_TEST));
    }

    public function testTestsOfUnverifiedDeclarationsAreReportedAndKept(): void
    {
        $this->generate();
        $this->files(['src/functions.php' => str_replace('return $x >= 18', 'return $x > 18', self::FUNCTIONS)]);
        $report = $this->generate();

        self::assertSame([self::STOCK_TEST => 'current', self::ADULT_TEST => 'retained'], $this->states($report));
        self::assertSame(0, $report->exitCode());
        self::assertStringStartsWith('Not verified (disproved): ', $report->declarations[1]->plan->notes[0]);
    }

    public function testUnreadableDirectoriesAreReportedBeforeAnythingIsWritten(): void
    {
        $locked = "{$this->directory}/tests/Contracts/locked";
        mkdir($locked, recursive: true);
        chmod($locked, 0);
        try {
            if (is_readable($locked)) {
                self::markTestSkipped('This user may read every directory.');
            }
            $report = $this->generate();
            self::assertSame(2, $report->exitCode());
            self::assertSame('Cannot search for obsolete test files.', $report->problems[0]->message);
            self::assertFileDoesNotExist("{$this->directory}/" . self::STOCK_TEST);
        } finally {
            chmod($locked, 0o700);
        }
    }

    public function testSourcesAreNamedAlikeHoweverTheyAreSelected(): void
    {
        $this->generate();

        self::assertSame([self::STOCK_TEST => 'current'], $this->states($this->generate(paths: ["{$this->directory}/src/../src/Stock.php"])));
        self::assertSame([self::STOCK_TEST => 'current'], $this->states($this->generate(paths: ['./src/Stock.php'])));
    }

    public function testNothingIsWrittenWhenASourceCannotBeAnalysed(): void
    {
        $this->files(['src/broken.php' => "<?php\nfunction ("]);
        $report = $this->generate();

        self::assertSame([self::STOCK_TEST => 'missing', self::ADULT_TEST => 'missing'], $this->states($report));
        self::assertSame(2, $report->exitCode());
        self::assertDirectoryDoesNotExist("{$this->directory}/tests");
    }

    public function testNamesUsedTwiceAreReported(): void
    {
        $this->files(['src/clash.php' => "<?php\nnamespace Shop;\nfinal class Is_AdultFunction { }\nfinal class IsAdultFunction { #[\\PHPVerify\\Ensures('\$result === 1')] public static function one(): int { return 1; } }\n"]);
        $report = $this->generate();

        self::assertSame(2, $report->exitCode());
        self::assertStringContainsString('needs the same test file as another declaration', $report->problems[0]->message);
    }

    public function testOverwriteMustNameAFileOfThisRun(): void
    {
        $this->files(['tests/MineTest.php' => "<?php\n// mine\n"]);

        self::assertSame(2, $this->generate(overwrite: ['tests/MineTest.php'])->exitCode());
        self::assertSame(2, $this->generate(check: true, overwrite: [self::STOCK_TEST])->exitCode());
        self::assertSame("<?php\n// mine\n", $this->read('tests/MineTest.php'));
    }

    public function testUnwritableFilesAreReported(): void
    {
        $this->files(['tests/Contracts' => 'a file']);
        $report = $this->generate();

        self::assertSame(2, $report->exitCode());
        self::assertSame('Cannot write the test file.', $report->problems[0]->message);
    }

    #[DataProvider('configurations')]
    public function testConfiguration(string $content, string $message): void
    {
        $this->files(['phpverify.json' => $content]);
        $report = $this->generate();

        self::assertSame(2, $report->exitCode());
        self::assertStringContainsString($message, $report->problems[0]->message);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function configurations(): iterable
    {
        yield 'missing' => ['{"paths": ["src"]}', 'No place for generated tests'];
        yield 'not an object' => ['{"paths": ["src"], "tests": "tests"}', '"tests" must be an object'];
        yield 'incomplete' => ['{"paths": ["src"], "tests": {"path": "tests"}}', '"tests" must be an object'];
        yield 'unknown key' => ['{"paths": ["src"], "tests": {"path": "tests", "namespace": "A", "suffix": "x"}}', '"tests" must be an object'];
        yield 'empty path' => ['{"paths": ["src"], "tests": {"path": "", "namespace": "A"}}', '"tests" must be an object'];
        yield 'wrong type' => ['{"paths": ["src"], "tests": {"path": "tests", "namespace": 1}}', '"tests" must be an object'];
        yield 'code in the namespace' => ['{"paths": ["src"], "tests": {"path": "tests", "namespace": "A; exit"}}', 'is not a namespace'];
        yield 'empty segment' => ['{"paths": ["src"], "tests": {"path": "tests", "namespace": "A\\\\\\\\B"}}', 'is not a namespace'];
    }

    public function testConfiguredDirectoryIsRelativeToTheConfigurationFile(): void
    {
        $this->files(['config/phpverify.json' => '{"paths": ["../src/Stock.php"], "tests": {"path": "../out", "namespace": ""}}']);
        $report = (new GenerationRunner())->generate(new GenerationRequestData(new RunRequestData($this->directory, configurationFile: 'config/phpverify.json')));

        self::assertSame(['out/Shop/StockContractTest.php' => 'created'], $this->states($report));
        self::assertStringContainsString("\nnamespace Shop;\n", $this->read('out/Shop/StockContractTest.php'));
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('commandLines')]
    public function testStandaloneCommand(array $arguments, int $exit, string $output, string $errors): void
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/../bin/phpverify', ...$arguments], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $this->directory);
        [$written, $failed] = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];

        self::assertSame($exit, proc_close($process), $failed);
        self::assertStringContainsString($output, $written);
        self::assertStringContainsString($errors, $failed);
        self::assertSame($errors === '', $failed === '');
    }

    /**
     * @return iterable<string, array{list<string>, int, string, string}>
     */
    public static function commandLines(): iterable
    {
        yield 'generated' => [['generate-tests'], 0, 'tests/Contracts/Shop/StockContractTest.php [created] The file was created.', ''];
        yield 'reasons' => [['generate-tests'], 0, "src/functions.php:5 Shop\\weak [tests: 0]\n  Skipped inputs: 7, because the contract does not determine the result.\n", ''];
        yield 'checked' => [['generate-tests', '--check', 'src/Stock.php'], 1, 'StockContractTest.php [missing]', ''];
        yield 'json' => [['generate-tests', '--format=json', '--check'], 1, '"exitCode": 1', ''];
        yield 'unknown format' => [['generate-tests', '--format=xml'], 2, '', 'Unknown report format "xml"'];
        yield 'flag with a value' => [['generate-tests', '--check=1'], 2, '', 'Unknown option --check=1'];
        yield 'option of the other command' => [['verify', '--check', 'src'], 2, '', 'Unknown option --check'];
        yield 'overwriting' => [['generate-tests', '--overwrite=nothing.php'], 2, '', 'nothing.php: No tests are generated for this file'];
    }

    /**
     * Generates tests in the project.
     *
     * @param list<string> $overwrite
     * @param list<string> $paths
     * @param string|null $undecided Integer the solver of generation does not decide any formula with.
     */
    private function generate(bool $check = false, array $overwrite = [], array $paths = [], ?string $undecided = null): GenerationReportData
    {
        $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $planner = $undecided === null ? null : TestPlanner::create(new SourceVerifier($solver), new class($solver, $undecided) implements Solver {
            public function __construct(private readonly Solver $solver, private readonly string $undecided) {}

            public function check(array $variables, string $formula): SolverResult
            {
                return preg_match("/ {$this->undecided}\\)/", $formula) === 1 ? new SolverResult(SolverStatus::Unknown) : $this->solver->check($variables, $formula);
            }
        });

        return (new GenerationRunner(planner: $planner))->generate(new GenerationRequestData(new RunRequestData($this->directory, $paths), $check, $overwrite));
    }

    /**
     * @return array<string, string> State by path.
     */
    private function states(GenerationReportData $report): array
    {
        return array_column(array_map(static fn (TestFileReportData $file): array => [$file->path, $file->state->value], $report->files), 1, 0);
    }

    private function read(string $path): string
    {
        return (string) file_get_contents("{$this->directory}/{$path}");
    }

    /**
     * @param array<string, string> $files
     */
    private function files(array $files): void
    {
        foreach ($files as $path => $content) {
            $target = "{$this->directory}/{$path}";
            is_dir(dirname($target)) || mkdir(dirname($target), recursive: true);
            file_put_contents($target, $content);
        }
    }
}
