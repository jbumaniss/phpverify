<?php

declare(strict_types=1);

namespace PHPVerify\Bridge\Laravel;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use PHPVerify\Bridge\Console\GenerateTestsCommand;
use PHPVerify\Bridge\Console\VerifyCommand;

/**
 * Adds the `phpverify:verify` and `phpverify:generate-tests` Artisan commands; register it only in development and testing environments.
 */
final class PHPVerifyServiceProvider extends ServiceProvider
{
    /**
     * Binds the commands to the application's base directory.
     */
    public function register(): void
    {
        $this->app->bind(VerifyCommand::class, static fn (Application $app): VerifyCommand => new VerifyCommand($app->basePath()));
        $this->app->bind(GenerateTestsCommand::class, static fn (Application $app): GenerateTestsCommand => new GenerateTestsCommand($app->basePath()));
    }

    /**
     * Adds the commands to Artisan.
     */
    public function boot(): void
    {
        $this->commands([VerifyCommand::class, GenerateTestsCommand::class]);
    }
}
