<?php

namespace Panoro;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Panoro\Console\DoctorCommand;
use Panoro\Console\ExportCommand;
use Panoro\Console\NightlyCommand;
use Panoro\Console\PushCommand;

class PanoroServiceProvider extends ServiceProvider
{
    /**
     * Used when `panoro.archive_time` is not a valid time of day.
     */
    public const DEFAULT_ARCHIVE_TIME = '04:00';

    /**
     * Minutes after which a nightly run that never finished no longer blocks the next one.
     */
    private const OVERLAP_EXPIRES_AFTER = 120;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/panoro.php', 'panoro');

        $this->app->bind(PanoroClient::class, static fn (): PanoroClient => new PanoroClient(
            trim((string) config('panoro.base_url')),
            trim((string) config('panoro.token')),
        ));
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/panoro.php' => config_path('panoro.php'),
        ], 'panoro-config');

        $this->commands([
            NightlyCommand::class,
            PushCommand::class,
            DoctorCommand::class,
            ExportCommand::class,
        ]);

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('panoro:nightly')
                ->dailyAt(self::archiveTime())
                ->withoutOverlapping(self::OVERLAP_EXPIRES_AFTER);
        });
    }

    /**
     * The configured archive time, or the default when it is not HH:MM.
     *
     * An invalid time would become an invalid cron expression and break the
     * app's whole schedule, not just this entry.
     */
    public static function archiveTime(): string
    {
        $time = config('panoro.archive_time');

        return self::isValidTime($time) ? $time : self::DEFAULT_ARCHIVE_TIME;
    }

    /**
     * @phpstan-assert-if-true string $time
     */
    public static function isValidTime(mixed $time): bool
    {
        return is_string($time) && preg_match('/\A([01]?\d|2[0-3]):[0-5]\d\z/', $time) === 1;
    }
}
