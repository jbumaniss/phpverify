<?php

declare(strict_types=1);

namespace PHPVerify\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Runner\Data\RunRequestData;
use PHPVerify\Runner\VerificationRunner;
use PHPVerify\VerificationStatus;

/**
 * Runs the console command inside real Laravel and Symfony applications, installed by install.sh below the
 * directory named by `PHPVERIFY_APPS`.
 */
final class FrameworkIntegrationTest extends TestCase
{
    private const string COMMAND = 'phpverify:verify';

    #[DataProvider('applications')]
    public function testCommandReportsWhatTheStandaloneCommandReports(?string $directory): void
    {
        $console = $this->console($directory);
        $standalone = [PHP_BINARY, 'vendor/bin/phpverify', 'verify'];

        $configured = $this->execute($directory, [...$console, self::COMMAND]);
        self::assertSame(0, $configured[0], $configured[1] . $configured[2]);
        self::assertStringContainsString('domain/Checkout.php:16 Shop\Checkout::buy [verified]', $configured[1]);
        self::assertSame('', $configured[2]);

        foreach ([[], ['--format=json'], ['--config=phpverify.json', '--exclude=domain/Order*.php'], ['domain/Checkout.php', 'missing'], ['--format=json', 'missing'], ['--format=xml']] as $arguments) {
            self::assertSame($this->execute($directory, [...$standalone, ...$arguments]), $this->execute($directory, [...$console, self::COMMAND, ...$arguments]), implode(' ', $arguments));
        }
    }

    #[DataProvider('applications')]
    public function testPathsAreRelativeToTheApplication(?string $directory): void
    {
        [$executable, $script] = $this->console($directory);

        self::assertSame(0, $this->execute("{$directory}/domain", [$executable, "{$directory}/{$script}", self::COMMAND, 'domain'])[0]);
    }

    #[DataProvider('applications')]
    public function testInvalidOptionIsNotReportedAsDisproved(?string $directory): void
    {
        [$exit, $output, $errors] = $this->execute($directory, [...$this->console($directory), self::COMMAND, '--exclud=domain']);

        self::assertSame([VerificationStatus::Unknown->exitCode(), ''], [$exit, $output]);
        self::assertStringContainsString('--exclud', $errors);
    }

    #[DataProvider('applications')]
    public function testCommandIsOnlyRegisteredForDevelopmentAndTesting(?string $directory): void
    {
        $list = fn (string $application, string $environment): array => $this->execute($application, [...$this->console($directory), 'list', '--raw'], $environment);

        foreach (['testing' => true, 'test' => true, 'prod' => false, 'production' => false] as $environment => $registered) {
            if (is_file("{$directory}/artisan") === in_array($environment, ['test', 'prod'], true)) {
                continue;
            }
            [$exit, $output] = $list($directory, $environment);
            self::assertSame([0, $registered], [$exit, str_contains($output, self::COMMAND)], $environment);
        }
    }

    #[DataProvider('applications')]
    public function testApplicationRunsWithoutDevelopmentDependencies(?string $directory): void
    {
        $production = "{$directory}-no-dev";
        $console = $this->console($directory);

        self::assertDirectoryExists("{$directory}/vendor/jbumaniss/phpverify");
        self::assertDirectoryDoesNotExist("{$production}/vendor/jbumaniss");
        self::assertDirectoryDoesNotExist("{$production}/vendor/nikic/php-parser");
        [$exit, $output] = $this->execute($production, [...$console, 'list', '--raw'], 'prod');
        self::assertSame([0, false], [$exit, str_contains($output, self::COMMAND)]);
        self::assertSame([0, '2', ''], $this->execute($production, [PHP_BINARY, '-r', 'require "vendor/autoload.php"; echo Shop\Checkout::buy(3, 250);'], 'prod'), 'Annotated code runs without the attribute classes.');
    }

    #[DataProvider('validations')]
    public function testFrameworkValidationEstablishesNothing(string $file, string $declaration, VerificationStatus $status): void
    {
        $report = (new VerificationRunner())->verify(new RunRequestData(__DIR__ . '/apps', [$file]));

        self::assertSame([[$declaration, $status]], array_map(static fn ($result): array => [$result->declaration(), $result->status], $report->results()));
    }

    /** @return iterable<string, array{string, string, VerificationStatus}> */
    public static function validations(): iterable
    {
        yield 'Laravel validation rules' => ['laravel/app/Http/Requests/PlaceOrderRequest.php', 'App\Http\Requests\PlaceOrderRequest::quantity', VerificationStatus::Unknown];
        yield 'Symfony constraints' => ['symfony/src/Dto/PlaceOrder.php', 'App\Dto\PlaceOrder::__construct', VerificationStatus::Disproved];
    }

    /** @return iterable<string, array{string|null}> */
    public static function applications(): iterable
    {
        $directories = array_filter(glob((getenv('PHPVERIFY_APPS') ?: '/nonexistent') . '/*', GLOB_ONLYDIR), static fn (string $directory): bool => is_dir("{$directory}-no-dev"));
        foreach ($directories as $directory) {
            yield basename($directory) => [$directory];
        }
        if ($directories === []) {
            yield 'none installed' => [null];
        }
    }

    /** @return array{string, string} Executable and console script of the application. */
    private function console(?string $directory): array
    {
        return $directory === null
            ? self::markTestSkipped('Install applications with tests/Integration/install.sh and set PHPVERIFY_APPS to their directory.')
            : [PHP_BINARY, is_file("{$directory}/artisan") ? 'artisan' : 'bin/console'];
    }

    /**
     * @param list<string> $command
     * @return array{int, string, string} Exit code, output and error output.
     */
    private function execute(string $directory, array $command, ?string $environment = null): array
    {
        $environment ??= is_file("{$directory}/artisan") || is_file("{$directory}/../artisan") ? 'local' : 'dev';
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $directory, ['APP_ENV' => $environment] + getenv());
        [$output, $errors] = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];

        return [proc_close($process), $output, $errors];
    }
}
