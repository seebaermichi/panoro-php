<?php

namespace Panoro\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Panoro\CounterPusher;
use Panoro\Exceptions\PanoroRequestFailed;
use Panoro\PanoroClient;
use Throwable;

class PushCommand extends Command
{
    protected $signature = 'panoro:push
        {--from= : First day to send (Y-m-d). Default: `panoro.push_days` days ago}
        {--to= : Last day to send (Y-m-d). Default: today}';

    protected $description = 'Send the archived daily counters to Panoro';

    public function handle(PanoroClient $client, CounterPusher $pusher): int
    {
        if (! config('panoro.enabled')) {
            $this->components->warn('Panoro is disabled (PANORO_ENABLED=false): nothing sent.');

            return self::SUCCESS;
        }

        if (! $client->isConfigured()) {
            $this->components->warn('PANORO_TOKEN or PANORO_URL is not set: nothing sent.');

            return self::SUCCESS;
        }

        $today = CarbonImmutable::now()->startOfDay();
        $to = $this->day('to') ?? $today;
        $from = $this->day('from') ?? $today->subDays(max(1, (int) config('panoro.push_days')));

        if ($to === false || $from === false) {
            return self::FAILURE;
        }

        if ($from->greaterThan($to)) {
            $this->components->error('--from must not be after --to.');

            return self::FAILURE;
        }

        try {
            $result = $pusher->push($from->toDateString(), $to->toDateString());
        } catch (PanoroRequestFailed $e) {
            report($e);
            $this->components->error("Push failed: {$e->getMessage()}. The archive is untouched; rerun panoro:push to catch up.");

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Sent %d row(s) from %s to %s in %d request(s).',
            $result->sent,
            $from->toDateString(),
            $to->toDateString(),
            $result->blocks,
        ));

        if ($result->skipped > 0) {
            $this->components->warn(
                "Left out {$result->skipped} row(s): their names contain characters other than A-Z a-z 0-9 _ - or are longer than 255.",
            );
        }

        return self::SUCCESS;
    }

    /**
     * The day given in an option: null when the option is absent, false when it is not a date.
     */
    private function day(string $option): CarbonImmutable|false|null
    {
        $value = $this->option($option);

        if ($value === null || $value === '') {
            return null;
        }

        try {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', (string) $value);
        } catch (Throwable) {
            $day = null;
        }

        if ($day === null || $day->toDateString() !== $value) {
            $this->components->error("--{$option} must be a date like 2026-01-31.");

            return false;
        }

        return $day;
    }
}
