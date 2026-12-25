<?php

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('creates pan_analytics_daily with a unique key on date and name', function () {
    expect(Schema::hasColumns('pan_analytics_daily', ['id', 'date', 'name', 'impressions', 'hovers', 'clicks', 'created_at']))->toBeTrue();

    archived('2026-03-09', 'a');

    expect(fn () => archived('2026-03-09', 'a'))->toThrow(UniqueConstraintViolationException::class);
});

it('skips a table that already exists and keeps its rows', function () {
    archived('2026-03-09', 'kept', 4, 3, 2);
    DB::table('migrations')->where('migration', 'like', '%create_pan_analytics_daily_table')->delete();

    $this->artisan('migrate')->assertSuccessful();

    expect(DB::table('migrations')->where('migration', 'like', '%create_pan_analytics_daily_table')->count())->toBe(1)
        ->and(snapshotRow('2026-03-09', 'kept'))->toBe(['impressions' => 4, 'hovers' => 3, 'clicks' => 2]);
});
