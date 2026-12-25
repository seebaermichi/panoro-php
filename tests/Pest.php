<?php

use Illuminate\Support\Facades\DB;
use Panoro\PanAnalyticsDaily;
use Panoro\Tests\TestCase;

uses(TestCase::class)->in('Feature');

function panCounters(string $name, int $impressions, int $hovers, int $clicks): void
{
    DB::table('pan_analytics')->updateOrInsert(
        ['name' => $name],
        ['impressions' => $impressions, 'hovers' => $hovers, 'clicks' => $clicks],
    );
}

/**
 * @return array{impressions: int, hovers: int, clicks: int}
 */
function panCounterRow(string $name): array
{
    return (array) DB::table('pan_analytics')
        ->where('name', $name)
        ->select(['impressions', 'hovers', 'clicks'])
        ->sole();
}

/**
 * @return array{impressions: int, hovers: int, clicks: int}
 */
function snapshotRow(string $date, string $name): array
{
    return PanAnalyticsDaily::query()
        ->whereDate('date', $date)
        ->where('name', $name)
        ->firstOrFail()
        ->only(['impressions', 'hovers', 'clicks']);
}

/**
 * Makes the next statement of the given kind on the given table abort, inside whatever transaction is open.
 */
function failNextStatement(string $table, string $statement): void
{
    DB::unprepared("CREATE TRIGGER fail_{$table} BEFORE {$statement} ON {$table} BEGIN SELECT RAISE(ABORT, '{$statement} on {$table} failed'); END");
}

/**
 * Put one archived day into `pan_analytics_daily`.
 */
function archived(string $date, string $name, int $impressions = 1, int $hovers = 0, int $clicks = 0): void
{
    DB::table('pan_analytics_daily')->insert([
        'date' => $date,
        'name' => $name,
        'impressions' => $impressions,
        'hovers' => $hovers,
        'clicks' => $clicks,
        'created_at' => now(),
    ]);
}

/**
 * The archive as plain rows, to prove a push changed nothing.
 *
 * @return list<array<string, mixed>>
 */
function archiveRows(): array
{
    return DB::table('pan_analytics_daily')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
}
