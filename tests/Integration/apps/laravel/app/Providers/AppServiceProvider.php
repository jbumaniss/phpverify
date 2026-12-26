<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use PHPVerify\Bridge\Laravel\PHPVerifyServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if ($this->app->environment('local', 'testing') && class_exists(PHPVerifyServiceProvider::class)) {
            $this->app->register(PHPVerifyServiceProvider::class);
        }
    }
}
