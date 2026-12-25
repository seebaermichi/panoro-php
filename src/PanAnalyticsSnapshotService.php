<?php

namespace Panoro;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Pan\Contracts\AnalyticsRepository;
use Pan\PanConfiguration;
use Pan\ValueObjects\Analytic;
use Throwable;

/**
 * Moves the current Pan counters into one dated snapshot.
 *
 * `pan_analytics` holds undated running totals, so each snapshot row is one
 * day's activity for one tracked name. Instead of truncating the counters,
 * the archive subtracts exactly what it read, so an event Pan records while
 * the archive runs stays in `pan_analytics` for the next night.
 *
 * The snapshot is upserted on the [date, name] unique index and the counters
 * are added to an existing row, so a re-run for the same date archives only
 * what was recorded since the first run. Adding is safe because every count
 * written here was removed from `pan_analytics` in the same transaction: a
 * re-run can never read a count that is already in the snapshot.
 */
class PanAnalyticsSnapshotService
{
    public function __construct(private AnalyticsRepository $repository) {}

    /**
     * Archive the counters under the given date (Y-m-d) and release them from `pan_analytics`.
     *
     * The upsert and the decrement run in one transaction on Pan's connection:
     * if either fails, neither table changes. The drained rows are deleted only
     * after the commit — see deleteDrained(). Writes nothing when there are no
     * counters, and no snapshot row for a name read as all zero.
     */
    public function archive(string $date): void
    {
        $analytics = $this->repository->all();

        if ($analytics === []) {
            return;
        }

        $connection = $this->connection();

        $connection->transaction(function () use ($connection, $analytics, $date): void {
            $this->upsertSnapshot($connection, $analytics, $date);
            $this->decrement($connection, $analytics);
        });

        $this->deleteDrained($connection, $analytics);
    }

    /**
     * Add the read counters to the snapshot rows for the date, inserting the missing ones.
     *
     * Names read as all zero carry no activity and get no row. The existing rows
     * are read with a lock, inside the archive's transaction, so an overlapping
     * run waits instead of adding to the same old values.
     *
     * @param  array<int, Analytic>  $analytics
     */
    private function upsertSnapshot(Connection $connection, array $analytics, string $date): void
    {
        $active = array_values(array_filter($analytics, static fn (Analytic $analytic): bool => ! self::isZero($analytic)));

        if ($active === []) {
            return;
        }

        $existing = PanAnalyticsDaily::on($connection->getName())
            ->where('date', $date)
            ->whereIn('name', array_map(static fn (Analytic $analytic): string => $analytic->name, $active))
            ->lockForUpdate()
            ->get()
            ->keyBy('name');

        $now = now();

        $rows = array_map(static function (Analytic $analytic) use ($existing, $date, $now): array {
            $archived = $existing->get($analytic->name);

            return [
                'date' => $date,
                'name' => $analytic->name,
                'impressions' => $analytic->impressions + ($archived->impressions ?? 0),
                'hovers' => $analytic->hovers + ($archived->hovers ?? 0),
                'clicks' => $analytic->clicks + ($archived->clicks ?? 0),
                'created_at' => $now,
            ];
        }, $active);

        PanAnalyticsDaily::on($connection->getName())->upsert(
            $rows,
            ['date', 'name'],
            ['impressions', 'hovers', 'clicks'],
        );
    }

    /**
     * Subtract the archived values from each counter row, matched by id.
     *
     * @param  array<int, Analytic>  $analytics
     */
    private function decrement(Connection $connection, array $analytics): void
    {
        foreach ($analytics as $analytic) {
            if (self::isZero($analytic)) {
                continue;
            }

            $connection->table('pan_analytics')
                ->where('id', $analytic->id)
                ->decrementEach([
                    'impressions' => $analytic->impressions,
                    'hovers' => $analytic->hovers,
                    'clicks' => $analytic->clicks,
                ]);
        }
    }

    /**
     * Delete the archived rows whose counters are all zero, after the archive has committed.
     *
     * Inside the transaction this would lose events on MySQL: an increment
     * blocked on the decrement's row lock would resume after the commit, find
     * the row deleted and update nothing. Run after the commit, the increment
     * lands on the drained row first and the zero check, re-evaluated in this
     * one statement, keeps it.
     *
     * A failure here is reported, not thrown: the snapshot is already committed,
     * and the leftover rows are all zero: the next run writes no snapshot for them
     * and deletes them.
     *
     * @param  array<int, Analytic>  $analytics
     */
    private function deleteDrained(Connection $connection, array $analytics): void
    {
        try {
            $connection->table('pan_analytics')
                ->whereIn('id', array_map(static fn (Analytic $analytic): int => $analytic->id, $analytics))
                ->where('impressions', 0)
                ->where('hovers', 0)
                ->where('clicks', 0)
                ->delete();
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function isZero(Analytic $analytic): bool
    {
        return $analytic->impressions === 0 && $analytic->hovers === 0 && $analytic->clicks === 0;
    }

    /**
     * Pan's configured connection, so the archive and the counters share one transaction.
     */
    private function connection(): Connection
    {
        return DB::connection(PanConfiguration::instance()->getDatabaseConnection());
    }
}
