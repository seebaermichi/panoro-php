<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Pan\Contracts\AnalyticsRepository;
use Pan\Enums\EventType;
use Panoro\PanAnalyticsDaily;
use Panoro\PanAnalyticsSnapshotService;

it('copies the current counters into one row per name for the given date', function () {
    panCounters('upgrade-button', 12, 4, 2);
    panCounters('share-button', 7, 0, 3);

    app(PanAnalyticsSnapshotService::class)->archive('2026-09-27');

    expect(PanAnalyticsDaily::count())->toBe(2)
        ->and(snapshotRow('2026-09-27', 'upgrade-button'))->toBe(['impressions' => 12, 'hovers' => 4, 'clicks' => 2])
        ->and(snapshotRow('2026-09-27', 'share-button'))->toBe(['impressions' => 7, 'hovers' => 0, 'clicks' => 3])
        ->and(PanAnalyticsDaily::first()->created_at)->not->toBeNull();
});

it('deletes the counter rows it archived in full, including rows that were already zero', function () {
    panCounters('upgrade-button', 12, 4, 2);
    panCounters('idle-button', 0, 0, 0);

    app(PanAnalyticsSnapshotService::class)->archive('2026-09-27');

    expect(DB::table('pan_analytics')->count())->toBe(0);
});

it('keeps the events recorded after the counters were read', function () {
    panCounters('upgrade-button', 12, 4, 2);
    $pan = app(AnalyticsRepository::class);

    // Pan records events while the archive runs: one on a name it has
    // just read, one on a name it has not seen.
    $this->instance(AnalyticsRepository::class, new class($pan) implements AnalyticsRepository
    {
        public function __construct(private AnalyticsRepository $pan) {}

        public function all(): array
        {
            $analytics = $this->pan->all();

            $this->pan->increment('upgrade-button', EventType::CLICK);
            $this->pan->increment('upgrade-button', EventType::IMPRESSION);
            $this->pan->increment('share-button', EventType::HOVER);

            return $analytics;
        }

        public function increment(string $name, EventType $event): void
        {
            $this->pan->increment($name, $event);
        }

        public function flush(): void
        {
            $this->pan->flush();
        }

        public function delete(int $id): int
        {
            return $this->pan->delete($id);
        }
    });

    app(PanAnalyticsSnapshotService::class)->archive('2026-09-27');

    expect(snapshotRow('2026-09-27', 'upgrade-button'))->toBe(['impressions' => 12, 'hovers' => 4, 'clicks' => 2])
        ->and(PanAnalyticsDaily::count())->toBe(1)
        ->and(DB::table('pan_analytics')->count())->toBe(2)
        ->and(panCounterRow('upgrade-button'))->toBe(['impressions' => 1, 'hovers' => 0, 'clicks' => 1])
        ->and(panCounterRow('share-button'))->toBe(['impressions' => 0, 'hovers' => 1, 'clicks' => 0]);
});

it('deletes the drained rows only after the archive has committed, keeping a row incremented in between', function () {
    panCounters('upgrade-button', 12, 4, 2);
    $connection = DB::connection();
    $outerLevel = $connection->transactionLevel();

    // On MySQL, an increment blocked on the decrement's row lock lands right
    // after the commit — the delete must see it and keep the row.
    $deleteLevel = null;
    $connection->beforeExecuting(function (string $sql) use ($connection, &$deleteLevel): void {
        if ($deleteLevel !== null || ! str_starts_with($sql, 'delete from "pan_analytics"')) {
            return;
        }

        $deleteLevel = $connection->transactionLevel();
        $connection->table('pan_analytics')->where('name', 'upgrade-button')->increment('clicks');
    });

    app(PanAnalyticsSnapshotService::class)->archive('2026-09-27');

    expect($deleteLevel)->toBe($outerLevel)
        ->and(snapshotRow('2026-09-27', 'upgrade-button'))->toBe(['impressions' => 12, 'hovers' => 4, 'clicks' => 2])
        ->and(panCounterRow('upgrade-button'))->toBe(['impressions' => 0, 'hovers' => 0, 'clicks' => 1]);
});

it('leaves the counters untouched when the upsert fails', function () {
    panCounters('upgrade-button', 12, 4, 2);
    failNextStatement('pan_analytics_daily', 'INSERT');

    expect(fn () => app(PanAnalyticsSnapshotService::class)->archive('2026-09-27'))
        ->toThrow(QueryException::class, 'INSERT on pan_analytics_daily failed');

    expect(panCounterRow('upgrade-button'))->toBe(['impressions' => 12, 'hovers' => 4, 'clicks' => 2])
        ->and(PanAnalyticsDaily::count())->toBe(0);
});

it('rolls back the snapshot when the decrement fails', function () {
    panCounters('upgrade-button', 12, 4, 2);
    failNextStatement('pan_analytics', 'UPDATE');

    expect(fn () => app(PanAnalyticsSnapshotService::class)->archive('2026-09-27'))
        ->toThrow(QueryException::class, 'UPDATE on pan_analytics failed');

    expect(panCounterRow('upgrade-button'))->toBe(['impressions' => 12, 'hovers' => 4, 'clicks' => 2])
        ->and(PanAnalyticsDaily::count())->toBe(0);
});

it('keeps the snapshot and reports, without throwing, when deleting the drained rows fails', function () {
    Exceptions::fake();
    panCounters('upgrade-button', 12, 4, 2);
    failNextStatement('pan_analytics', 'DELETE');

    app(PanAnalyticsSnapshotService::class)->archive('2026-09-27');

    Exceptions::assertReported(fn (QueryException $e) => str_contains($e->getMessage(), 'DELETE on pan_analytics failed'));
    expect(snapshotRow('2026-09-27', 'upgrade-button'))->toBe(['impressions' => 12, 'hovers' => 4, 'clicks' => 2])
        ->and(panCounterRow('upgrade-button'))->toBe(['impressions' => 0, 'hovers' => 0, 'clicks' => 0]);
});

it('deletes the zero rows a failed delete left behind on the next run', function () {
    Exceptions::fake();
    panCounters('upgrade-button', 12, 4, 2);
    failNextStatement('pan_analytics', 'DELETE');
    $service = app(PanAnalyticsSnapshotService::class);
    $service->archive('2026-09-27');

    DB::unprepared('DROP TRIGGER fail_pan_analytics');
    $service->archive('2026-09-28');

    expect(DB::table('pan_analytics')->count())->toBe(0)
        ->and(snapshotRow('2026-09-27', 'upgrade-button'))->toBe(['impressions' => 12, 'hovers' => 4, 'clicks' => 2]);
});

it('adds the counters recorded since the first run when the same date is archived again', function () {
    panCounters('a', 0, 0, 3);
    $service = app(PanAnalyticsSnapshotService::class);
    $service->archive('2026-10-01');

    panCounters('a', 0, 0, 2);
    $service->archive('2026-10-01');

    expect(PanAnalyticsDaily::count())->toBe(1)
        ->and(snapshotRow('2026-10-01', 'a'))->toBe(['impressions' => 0, 'hovers' => 0, 'clicks' => 5])
        ->and(DB::table('pan_analytics')->where('name', 'a')->exists())->toBeFalse();
});

it('inserts a name that only appears in the re-run of the same date', function () {
    panCounters('a', 1, 0, 3);
    $service = app(PanAnalyticsSnapshotService::class);
    $service->archive('2026-10-01');

    panCounters('b', 4, 2, 1);
    $service->archive('2026-10-01');

    expect(PanAnalyticsDaily::count())->toBe(2)
        ->and(snapshotRow('2026-10-01', 'a'))->toBe(['impressions' => 1, 'hovers' => 0, 'clicks' => 3])
        ->and(snapshotRow('2026-10-01', 'b'))->toBe(['impressions' => 4, 'hovers' => 2, 'clicks' => 1]);
});

it('writes no snapshot row for a name read as all zero, and still deletes its counter row', function () {
    panCounters('idle-button', 0, 0, 0);
    panCounters('upgrade-button', 12, 4, 2);

    app(PanAnalyticsSnapshotService::class)->archive('2026-09-27');

    expect(PanAnalyticsDaily::count())->toBe(1)
        ->and(PanAnalyticsDaily::where('name', 'idle-button')->exists())->toBeFalse()
        ->and(snapshotRow('2026-09-27', 'upgrade-button'))->toBe(['impressions' => 12, 'hovers' => 4, 'clicks' => 2])
        ->and(DB::table('pan_analytics')->count())->toBe(0);
});

it('writes no snapshot at all when every counter reads zero', function () {
    panCounters('idle-button', 0, 0, 0);

    app(PanAnalyticsSnapshotService::class)->archive('2026-09-27');

    expect(PanAnalyticsDaily::count())->toBe(0)
        ->and(DB::table('pan_analytics')->count())->toBe(0);
});

it('writes new rows for a different date and leaves the earlier day untouched', function () {
    panCounters('upgrade-button', 12, 4, 2);
    $service = app(PanAnalyticsSnapshotService::class);
    $service->archive('2026-09-27');

    panCounters('upgrade-button', 3, 1, 0);
    $service->archive('2026-09-28');

    expect(PanAnalyticsDaily::count())->toBe(2)
        ->and(snapshotRow('2026-09-27', 'upgrade-button'))->toBe(['impressions' => 12, 'hovers' => 4, 'clicks' => 2])
        ->and(snapshotRow('2026-09-28', 'upgrade-button'))->toBe(['impressions' => 3, 'hovers' => 1, 'clicks' => 0]);
});

it('writes nothing when there are no counters', function () {
    app(PanAnalyticsSnapshotService::class)->archive('2026-09-27');

    expect(PanAnalyticsDaily::count())->toBe(0)
        ->and(DB::table('pan_analytics')->count())->toBe(0);
});
