<?php

namespace Panoro\Console;

use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Pan\Contracts\AnalyticsRepository;
use Pan\PanConfiguration;
use Panoro\Exceptions\PanoroRequestFailed;
use Panoro\PanoroClient;
use Panoro\PanoroServiceProvider;
use Throwable;

class DoctorCommand extends Command
{
    protected $signature = 'panoro:doctor';

    protected $description = 'Check that this app is set up to send its Pan counters to Panoro';

    private bool $healthy = true;

    public function handle(Schedule $schedule, PanoroClient $client): int
    {
        $this->healthy = true;

        $this->check('Panoro is enabled', (bool) config('panoro.enabled'), 'PANORO_ENABLED is false');

        $pan = interface_exists(AnalyticsRepository::class) && $this->laravel->bound(AnalyticsRepository::class);
        $counting = $pan && $this->hasTable('pan_analytics');
        $this->check(
            'Pan is installed and `pan_analytics` exists',
            $counting,
            $pan ? 'run `php artisan install:pan`' : 'run `composer require panphp/pan`',
        );

        if ($counting) {
            $this->warnAboutLimit();
        }

        $this->check('`pan_analytics_daily` exists', $this->hasTable('pan_analytics_daily'), 'run `php artisan migrate`');

        $entry = $this->scheduleEntry($schedule);
        $time = config('panoro.archive_time');
        $this->check(
            'panoro:nightly is scheduled'.($entry === null ? '' : " ({$entry->expression}, {$this->timezone($entry)})"),
            $entry !== null && PanoroServiceProvider::isValidTime($time),
            $entry === null
                ? 'the schedule has no panoro:nightly entry'
                : 'PANORO_ARCHIVE_TIME is not a time like 04:00, using '.PanoroServiceProvider::DEFAULT_ARCHIVE_TIME,
        );

        $configured = $client->isConfigured();
        $this->check('PANORO_TOKEN and PANORO_URL are set', $configured, 'add both to the .env file');

        $token = $this->ping($client, $configured);

        $this->newLine();

        if (! $this->healthy) {
            $this->components->error('Something is missing, see above.');

            return self::FAILURE;
        }

        if ($token === PanoroClient::TOKEN_READ) {
            $this->components->info('All good for panoro:export. Sending counters needs the delivery token.');

            return self::SUCCESS;
        }

        $this->components->info('All good. The app\'s scheduler must be running for the nightly push.');

        return self::SUCCESS;
    }

    /**
     * The kind of the token, or null when it is unknown.
     *
     * @return PanoroClient::TOKEN_*|null
     */
    private function ping(PanoroClient $client, bool $configured): ?string
    {
        if (! $configured) {
            $this->check('Panoro answers', false, 'skipped: token or address missing');

            return null;
        }

        try {
            ['project' => $project, 'token' => $token] = $client->ping();
        } catch (PanoroRequestFailed $e) {
            $this->check('Panoro answers', false, $e->getMessage());

            return null;
        }

        $this->check("Panoro answers (project: {$project})", true);

        if ($token !== null) {
            $this->check($token === PanoroClient::TOKEN_READ
                ? 'The token may only read: panoro:export works, panoro:push is refused'
                : 'The token may send and read', true);
        }

        return $token;
    }

    private function check(string $label, bool $passed, string $hint = ''): void
    {
        if ($passed) {
            $this->line("  <fg=green>OK</>    {$label}");

            return;
        }

        $this->healthy = false;
        $this->line("  <fg=red>FAIL</>  {$label}".($hint === '' ? '' : " — {$hint}"));
    }

    /**
     * Pan adds no row for a new name once `pan_analytics` holds `maxAnalytics` rows, and reports it nowhere.
     *
     * The nightly run deletes emptied rows, so the table alone says little in the morning; an allow-list
     * longer than the limit is a problem at any time of day.
     */
    private function warnAboutLimit(): void
    {
        ['max_analytics' => $limit, 'allowed_analytics' => $allowed] = PanConfiguration::instance()->toArray();
        $allowed = array_unique($allowed);

        if (count($allowed) > $limit) {
            $this->caution(sprintf('Pan may count %d names, but its limit is %d', count($allowed), $limit));

            return;
        }

        $stored = DB::connection(PanConfiguration::instance()->getDatabaseConnection())
            ->table('pan_analytics')
            ->pluck('name')
            ->all();

        if (count($stored) < $limit || ($allowed !== [] && array_diff($allowed, $stored) === [])) {
            return;
        }

        $this->caution(sprintf('`pan_analytics` is full (%d names, limit %d)', count($stored), $limit));
    }

    /**
     * A finding that does not make the setup unhealthy, so the exit code stays the same.
     */
    private function caution(string $finding): void
    {
        $this->line("  <fg=yellow>WARN</>  {$finding} — names beyond the limit are not counted, raise it with `PanConfiguration::maxAnalytics()`");
    }

    /**
     * Whether the table exists on Pan's connection; a database that cannot be reached counts as no.
     */
    private function hasTable(string $table): bool
    {
        try {
            return Schema::connection(PanConfiguration::instance()->getDatabaseConnection())->hasTable($table);
        } catch (Throwable) {
            return false;
        }
    }

    private function scheduleEntry(Schedule $schedule): ?Event
    {
        foreach ($schedule->events() as $event) {
            if (str_contains((string) $event->command, 'panoro:nightly')) {
                return $event;
            }
        }

        return null;
    }

    private function timezone(Event $event): string
    {
        $timezone = $event->timezone;

        return $timezone instanceof \DateTimeZone ? $timezone->getName() : (string) $timezone;
    }
}
