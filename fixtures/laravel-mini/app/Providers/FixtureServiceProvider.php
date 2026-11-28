<?php

declare(strict_types=1);

namespace DpeFixture\Providers;

use Illuminate\Support\ServiceProvider;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;

final class FixtureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(LoggerInterface::class, fn () =>
            new Logger('dpe-fixture', [new NullHandler()])
        );
    }
}
