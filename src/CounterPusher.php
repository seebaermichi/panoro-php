<?php

namespace Panoro;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Pan\PanConfiguration;
use Panoro\Exceptions\PanoroRequestFailed;
use stdClass;

/**
 * Sends the archived days to Panoro.
 *
 * It only reads `pan_analytics_daily`: whatever happens to a push, the archive
 * stays as it is. The rows carry absolute values and Panoro overwrites them, so
 * pushing the same days again counts nothing twice.
 */
class CounterPusher
{
    /**
     * The most rows Panoro accepts in one request.
     */
    public const BLOCK_SIZE = 1000;

    /**
     * The names Panoro accepts. One other name would make it reject the whole block.
     */
    private const NAME_PATTERN = '/\A[A-Za-z0-9_-]{1,255}\z/';

    public function __construct(private PanoroClient $client) {}

    /**
     * Push every archived row from $from to $to (both Y-m-d, both included).
     *
     * @throws PanoroRequestFailed when a block fails; the blocks before it have arrived
     */
    public function push(string $from, string $to): PushResult
    {
        $sent = 0;
        $skipped = 0;
        $blocks = 0;

        DB::connection(PanConfiguration::instance()->getDatabaseConnection())
            ->table('pan_analytics_daily')
            ->whereDate('date', '>=', $from)
            ->whereDate('date', '<=', $to)
            ->select(['id', 'date', 'name', 'impressions', 'hovers', 'clicks'])
            ->chunkById(self::BLOCK_SIZE, function (Collection $rows) use (&$sent, &$skipped, &$blocks): void {
                $valid = [];

                foreach ($rows as $row) {
                    /** @var stdClass $row */
                    if (preg_match(self::NAME_PATTERN, (string) $row->name) !== 1) {
                        $skipped++;

                        continue;
                    }

                    $valid[] = [
                        'date' => substr((string) $row->date, 0, 10),
                        'name' => (string) $row->name,
                        'impressions' => (int) $row->impressions,
                        'hovers' => (int) $row->hovers,
                        'clicks' => (int) $row->clicks,
                    ];
                }

                if ($valid === []) {
                    return;
                }

                $this->client->sendCounters($valid);

                $sent += count($valid);
                $blocks++;
            });

        return new PushResult($sent, $skipped, $blocks);
    }
}
