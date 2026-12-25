<?php

namespace Panoro\Console;

use Illuminate\Console\Command;
use Panoro\PanAnalyticsSnapshotService;

/**
 * The one entry this package adds to the app's schedule: archive first, then push.
 *
 * It runs inline, without a queue job, because many apps have no worker.
 */
class NightlyCommand extends Command
{
    protected $signature = 'panoro:nightly';

    protected $description = 'Archive the Pan counters of the day and push the last days to Panoro';

    public function handle(PanAnalyticsSnapshotService $snapshots): int
    {
        if (! config('panoro.enabled')) {
            $this->components->warn('Panoro is disabled (PANORO_ENABLED=false): nothing archived, nothing sent.');

            return self::SUCCESS;
        }

        // Date the snapshot by the day the counting window mostly covers:
        // at the default early-morning run this is yesterday. A failing
        // archive throws and leaves the counters for the next run.
        $date = now()->subHours(12)->toDateString();
        $snapshots->archive($date);

        $this->components->info("Archived the Pan counters as {$date}.");

        // The archive is done whatever happens to the push: a failed push is
        // reported by panoro:push and caught up by one of the next nights.
        $this->call('panoro:push');

        return self::SUCCESS;
    }
}
