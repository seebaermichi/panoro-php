<?php

namespace Panoro\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Orchestra\Testbench\TestCase as Orchestra;
use Pan\Adapters\Laravel\Providers\PanServiceProvider;
use Panoro\PanoroServiceProvider;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    public const TOKEN = 'pnr_0123456789abcdefghijABCDEFGHIJ0123456789';

    public const URL = 'https://panoro.example';

    protected function getPackageProviders($app): array
    {
        return [
            PanServiceProvider::class,
            PanoroServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.timezone', 'UTC');
        $app['config']->set('panoro.token', self::TOKEN);
        $app['config']->set('panoro.base_url', self::URL);
    }

    protected function defineDatabaseMigrations(): void
    {
        // Pan publishes its migration into the app; here it is loaded from the vendor folder.
        $this->loadMigrationsFrom(__DIR__.'/../vendor/panphp/pan/database/migrations');
    }
}
