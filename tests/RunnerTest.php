<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Runner\Data\RunRequestData;
use PHPVerify\Runner\Output\StreamReportOutput;
use PHPVerify\Runner\VerificationRunner;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;

/**
 * Runs the shared runner and the standalone command on real directories.
 */
final class RunnerTest extends TestCase
{
    private const string MONEY = "<?php\nnamespace Shop;\nuse PHPVerify\\{Requires, Ensures};\nfinal class Money {\n    #[Requires('\$amount >= 0')]\n    #[Ensures('\$this->amount === \$amount')]\n    public function __construct(public readonly int \$amount) {}\n}\n";
    private const string WALLET = "<?php\nnamespace Shop;\nuse PHPVerify\\{Requires, Ensures};\n#[Requires('\$amount >= 0')]\n#[Ensures('\$result === \$amount')]\nfunction worth(int \$amount): int { return (new Money(\$amount))->amount; }\n";
    private const string WRONG = "<?php\n#[PHPVerify\\Ensures('\$result > \$x')]\nfunction wrong(int \$x): int { return \$x; }\n";
    private const string UNSUPPORTED = "<?php\n#[PHPVerify\\Ensures('\$result === 1')]\nfunction odd(int \$x): int\n{\n    if (\$x > 0) {\n        echo \$x;\n    }\n\n    return 1;\n}\n";

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phpverify-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }

    public function testDirectoryIsVerifiedAsOneProject(): void
    {
        $this->files(['src/Money.php' => self::MONEY, 'src/deep/wallet.php' => self::WALLET]);

        self::assertSame([
            0,
            "src/Money.php:5 Shop\\Money::__construct [verified] All postconditions hold within the supported model.\n"
            . "src/deep/wallet.php:4 Shop\\worth [verified] All postconditions hold within the supported model.\n",
            '',
        ], $this->execute(['src']));
    }

    public function testUnselectedDependencyIsNeverAssumed(): void
    {
        $this->files(['src/Money.php' => self::MONEY, 'src/wallet.php' => self::WALLET]);

        [$exit, $output] = $this->execute(['src'], excludes: ['src/Money.php']);

        self::assertSame(2, $exit);
        self::assertStringStartsWith('src/wallet.php:4 Shop\worth [unknown] ', $output);
    }

    /**
     * @param list<string> $paths
     * @param list<string> $excludes
     * @param list<string> $expected
     */
    #[DataProvider('selections')]
    public function testSelection(array $paths, array $excludes, array $expected): void
    {
        $this->files(array_fill_keys(['a/one.php', 'a/Two.php', 'a/b/three.php', 'a/b/c/four.php', 'a/note.txt', 'a/upper.PHP', 'ab/five.php', 'script'], self::WRONG));
        symlink("{$this->directory}/a", "{$this->directory}/linked");
        symlink("{$this->directory}/a/one.php", "{$this->directory}/ab/link.php");

        $report = $this->runner()->verify(new RunRequestData($this->directory, $paths, $excludes));

        self::assertSame($expected, array_map(static fn ($file): string => $file->path, $report->files));
    }

    /** @return iterable<string, array{list<string>, list<string>, list<string>}> */
    public static function selections(): iterable
    {
        yield 'recursive, in name order, only .php' => [['a'], [], ['a/Two.php', 'a/b/c/four.php', 'a/b/three.php', 'a/one.php']];
        yield 'trailing slash' => [['ab/'], [], ['ab/five.php']];
        yield 'links inside directories are skipped' => [['ab'], [], ['ab/five.php']];
        yield 'named file of any extension' => [['script', 'a/note.txt'], [], ['script', 'a/note.txt']];
        yield 'named link is followed' => [['linked'], ['linked/b'], ['linked/Two.php', 'linked/one.php']];
        yield 'file named twice is read once' => [['a/one.php', './a/../a/one.php', 'linked/one.php'], [], ['a/one.php']];
        yield 'excluded directory' => [['a'], ['a/b'], ['a/Two.php', 'a/one.php']];
        yield 'excluded directory, other spelling' => [['a'], ['./a/x/../b/'], ['a/Two.php', 'a/one.php']];
        yield 'excluded file' => [['a'], ['a/one.php', 'a/b'], ['a/Two.php']];
        yield 'exclusion is not a name prefix' => [['ab'], ['a'], ['ab/five.php']];
        yield 'wildcard stays in one segment' => [['a'], ['a/*.php'], ['a/b/c/four.php', 'a/b/three.php']];
        yield 'wildcard directory' => [['a', 'ab'], ['*/b/c'], ['a/Two.php', 'a/b/three.php', 'a/one.php', 'ab/five.php']];
        yield 'exclusion wins over a named file' => [['a/one.php', 'ab'], ['a'], ['ab/five.php']];
        yield 'root of the selection excluded' => [['a'], ['a'], []];
    }

    public function testSelectionBelowDirectoryNamedLikeAPattern(): void
    {
        $this->files(['[x]/a/one.php' => self::WRONG, '[x]/a/two.php' => self::WRONG]);

        $report = $this->runner()->verify(new RunRequestData("{$this->directory}/[x]", ['a'], ['a/o*.php']));

        self::assertSame(['a/two.php'], array_map(static fn ($file): string => $file->path, $report->files));
    }

    public function testConfigurationFileIsShared(): void
    {
        $this->files([
            'phpverify.json' => '{"paths": ["src"], "exclude": ["src/legacy"]}',
            'src/Money.php' => self::MONEY,
            'src/legacy/wrong.php' => self::WRONG,
            'other/wrong.php' => self::WRONG,
        ]);

        self::assertSame(0, $this->execute([])[0]);
        self::assertSame(2, $this->execute(['src/legacy'])[0], 'Configured exclusions also apply to requested paths.');
        self::assertSame(1, $this->execute(['other'])[0], 'Requested paths replace the configured ones.');
        self::assertSame(2, $this->execute([], excludes: ['src/Money.php'])[0], 'Requested exclusions are added.');
    }

    public function testConfiguredPathsAreRelativeToTheConfigurationFile(): void
    {
        $this->files(['build/verify.json' => '{"paths": ["../src"]}', 'src/wrong.php' => self::WRONG]);

        self::assertSame("build/../src/wrong.php:2 wrong [disproved] Postcondition violated.\n", preg_replace('/^  .*\n/m', '', $this->execute([], configuration: 'build/verify.json')[1]));
        self::assertSame(1, $this->execute([], configuration: "{$this->directory}/build/verify.json")[0]);
    }

    #[DataProvider('invalidConfigurations')]
    public function testInvalidConfigurationStopsTheRun(string $content, string $message): void
    {
        $this->files(['phpverify.json' => $content, 'src/Money.php' => self::MONEY]);

        self::assertSame([2, '', "{$message}\n"], $this->execute(['src']));
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidConfigurations(): iterable
    {
        yield 'malformed' => ['{', 'Invalid configuration file phpverify.json: Syntax error.'];
        yield 'not an object' => ['["src"]', 'Invalid configuration file phpverify.json: it must contain a JSON object.'];
        yield 'misspelled key' => ['{"excludes": []}', 'Invalid configuration file phpverify.json: unknown key "excludes".'];
        yield 'not a list' => ['{"paths": "src"}', 'Invalid configuration file phpverify.json: "paths" must be a list of strings.'];
        yield 'not strings' => ['{"exclude": [1]}', 'Invalid configuration file phpverify.json: "exclude" must be a list of strings.'];
        yield 'empty path' => ['{"exclude": [""]}', 'Paths and exclusions must not be empty.'];
    }

    public function testMissingConfigurationAndPaths(): void
    {
        self::assertSame([2, '', "Cannot read configuration file none.json.\n"], $this->execute(['.'], configuration: 'none.json'));
        self::assertSame([2, '', "No paths to verify: name files or directories, or list them under \"paths\" in phpverify.json.\n"], $this->execute([]));
        self::assertSame([2, '', "Unknown report format \"xml\"; use text or json.\n"], $this->execute(['.'], format: 'xml'));
    }

    public function testProblemsDoNotHideResults(): void
    {
        $this->files(['src/Money.php' => self::MONEY, 'src/broken.php' => "<?php\nfunction (", 'src/wrong.php' => self::WRONG]);

        [$exit, $output, $errors] = $this->execute(['src', 'missing']);

        self::assertSame(2, $exit);
        self::assertStringContainsString('Shop\Money::__construct [verified]', $output);
        self::assertStringContainsString("wrong [disproved] Postcondition violated.\n  ", $output);
        self::assertMatchesRegularExpression('~^Unknown path: missing\nsrc/broken\.php: Syntax error.* on line 2\n$~', $errors);
    }

    public function testNothingAnnotatedIsUnknown(): void
    {
        $this->files(['src/plain.php' => '<?php function plain(): void {}']);

        self::assertSame([2, '', "No annotated functions or methods found.\n"], $this->execute(['src']));
    }

    public function testJsonReport(): void
    {
        $this->files(['src/Money.php' => self::MONEY, 'src/broken.php' => '<?php (', 'src/odd.php' => self::UNSUPPORTED, 'src/wrong.php' => self::WRONG]);

        [$exit, $output, $errors] = $this->execute(['src'], format: 'json');
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('', $errors);
        self::assertSame(2, $exit);
        self::assertSame(['version', 'status', 'exitCode', 'summary', 'results', 'problems'], array_keys($report));
        self::assertSame([1, 'unknown', 2], [$report['version'], $report['status'], $report['exitCode']]);
        self::assertSame(['files' => 4, 'declarations' => 3, 'verified' => 1, 'disproved' => 1, 'unknown' => 1], $report['summary']);
        self::assertSame([
            'file' => 'src/Money.php', 'line' => 5, 'declaration' => 'Shop\Money::__construct', 'class' => 'Shop\Money', 'name' => '__construct',
            'status' => 'verified', 'message' => 'All postconditions hold within the supported model.', 'causeLine' => null, 'counterexample' => null,
        ], $report['results'][0]);
        self::assertSame([6, 'unknown', null], [$report['results'][1]['causeLine'], $report['results'][1]['status'], $report['results'][1]['class']]);
        self::assertNotNull($report['results'][2]['counterexample']);
        self::assertSame('src/broken.php', $report['problems'][0]['file']);
    }

    public function testJsonReportOfAFailedRunIsStillJson(): void
    {
        [$exit, $output, $errors] = $this->execute([], format: 'json');

        self::assertSame([2, ''], [$exit, $errors]);
        self::assertSame([], json_decode($output, true, flags: JSON_THROW_ON_ERROR)['results']);
    }

    public function testUnsupportedConstructIsLocated(): void
    {
        $this->files(['odd.php' => self::UNSUPPORTED]);

        self::assertMatchesRegularExpression('/^odd\.php:2 odd \[unknown\] .+ \(line 6\)\n$/', $this->execute(['odd.php'])[1]);
    }

    public function testInternalFailureIsReportedAsUnknown(): void
    {
        $this->files(['wrong.php' => self::WRONG]);
        $solver = $this->createStub(Solver::class);
        $solver->method('check')->willThrowException(new \LogicException('Broken solver.'));

        $report = (new VerificationRunner(new SourceVerifier($solver)))->verify(new RunRequestData($this->directory, ['wrong.php']));

        self::assertSame([2, 'Verification failed: Broken solver.'], [$report->status()->exitCode(), $report->problems[0]->message]);
    }

    /** @param list<string> $arguments */
    #[DataProvider('commandLines')]
    public function testStandaloneCommand(array $arguments, int $exit, string $output, string $errors): void
    {
        $this->files(['src/Money.php' => self::MONEY, 'src/wrong.php' => self::WRONG, '-odd.php' => self::MONEY]);

        $process = proc_open([PHP_BINARY, __DIR__ . '/../bin/phpverify', ...$arguments], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $this->directory);
        [$written, $failed] = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];

        self::assertSame($exit, proc_close($process));
        self::assertStringContainsString($output, $written);
        self::assertStringContainsString($errors, $failed);
        self::assertSame($errors === '', $failed === '');
        self::assertSame($output === '', $written === '');
    }

    /** @return iterable<string, array{list<string>, int, string, string}> */
    public static function commandLines(): iterable
    {
        yield 'verified' => [['verify', 'src/Money.php'], 0, 'src/Money.php:5 Shop\Money::__construct [verified]', ''];
        yield 'disproved' => [['verify', 'src'], 1, 'src/wrong.php:2 wrong [disproved]', ''];
        yield 'excluded' => [['verify', '--exclude=src/wrong.php', 'src'], 0, '[verified]', ''];
        yield 'json' => [['verify', '--format=json', 'src/Money.php'], 0, '"exitCode": 0', ''];
        yield 'dashed path' => [['verify', '--', '-odd.php'], 0, '-odd.php:5', ''];
        yield 'dashed path without separator' => [['verify', '-odd.php'], 2, '', 'Unknown option -odd.php'];
        yield 'unknown option' => [['verify', '--exclud=src', 'src'], 2, '', 'Usage: phpverify verify'];
        yield 'no command' => [[], 2, '', 'Usage: phpverify verify'];
        yield 'no paths' => [['verify'], 2, '', 'No paths to verify'];
        yield 'unknown path' => [['verify', 'src/Money.php', 'nope'], 2, '[verified]', 'Unknown path: nope'];
    }

    /** @param array<string, string> $files */
    private function files(array $files): void
    {
        foreach ($files as $path => $content) {
            $target = "{$this->directory}/{$path}";
            is_dir(dirname($target)) || mkdir(dirname($target), recursive: true);
            file_put_contents($target, $content);
        }
    }

    private function runner(): VerificationRunner
    {
        return new VerificationRunner(new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')));
    }

    /**
     * @param list<string> $paths
     * @param list<string> $excludes
     * @return array{int, string, string} Exit code, output and error output.
     */
    private function execute(array $paths, array $excludes = [], ?string $configuration = null, string $format = 'text'): array
    {
        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        $exit = $this->runner()->run(new RunRequestData($this->directory, $paths, $excludes, $configuration, $format), new StreamReportOutput($output, $errors));

        return [$exit, stream_get_contents($output, offset: 0), stream_get_contents($errors, offset: 0)];
    }
}
