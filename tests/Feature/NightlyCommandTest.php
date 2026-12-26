<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Panoro\Exceptions\PanoroRequestFailed;
use Panoro\PanAnalyticsDaily;
use Panoro\PanAnalyticsSnapshotService;

beforeEach(function () {
    Http::fake(['*' => Http::response(['project' => 'Demo Project', 'received' => 1])]);
    DB::table('pan_analytics')->insert(['name' => 'test-event', 'impressions' => 5, 'hovers' => 2, 'clicks' => 1]);
});

it('archives the counters dated per the counting window and releases them', function () {
    $this->artisan('panoro:nightly')->assertSuccessful();

    $row = PanAnalyticsDaily::sole();
    expect($row->date->toDateString())->toBe(now()->subHours(12)->toDateString())
        ->and($row->name)->toBe('test-event')
        ->and($row->impressions)->toBe(5)
        ->and($row->hovers)->toBe(2)
        ->and($row->clicks)->toBe(1)
        ->and(DB::table('pan_analytics')->count())->toBe(0);
});

it('labels the 04:00 UTC run with yesterday\'s date', function () {
    $this->travelTo(Carbon::parse('2026-09-28 04:00:00', 'UTC'));

    $this->artisan('panoro:nightly')->assertSuccessful();

    expect(PanAnalyticsDaily::sole()->date->toDateString())->toBe('2026-09-27');
});

it('pushes what it has just archived', function () {
    $this->travelTo(Carbon::parse('2026-09-28 04:00:00', 'UTC'));

    $this->artisan('panoro:nightly')->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request['rows'] === [
        ['date' => '2026-09-27', 'name' => 'test-event', 'impressions' => 5, 'hovers' => 2, 'clicks' => 1],
    ]);
});

it('keeps the counters when the archive fails, and sends nothing', function () {
    $snapshots = Mockery::mock(PanAnalyticsSnapshotService::class);
    $snapshots->shouldReceive('archive')->once()->andThrow(new RuntimeException('archive failed'));
    $this->instance(PanAnalyticsSnapshotService::class, $snapshots);

    expect(fn () => $this->artisan('panoro:nightly')->run())->toThrow(RuntimeException::class, 'archive failed');

    expect(DB::table('pan_analytics')->count())->toBe(1)
        ->and(PanAnalyticsDaily::count())->toBe(0);
    Http::assertNothingSent();
});

it('archives without sending when no token is set', function (?string $token) {
    config(['panoro.token' => $token]);

    $this->artisan('panoro:nightly')->assertSuccessful();

    expect(PanAnalyticsDaily::sole()->impressions)->toBe(5)
        ->and(DB::table('pan_analytics')->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'null' => [null],
    'empty string' => [''],
]);

it('neither archives nor sends when disabled', function () {
    config(['panoro.enabled' => false]);

    $this->artisan('panoro:nightly')->assertSuccessful();
    $this->artisan('panoro:push')->assertSuccessful();

    expect(PanAnalyticsDaily::count())->toBe(0)
        ->and(panCounterRow('test-event'))->toBe(['impressions' => 5, 'hovers' => 2, 'clicks' => 1]);
    Http::assertNothingSent();
});

it('ends with the archive done when the push fails, and reports the failure', function () {
    Exceptions::fake();
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['message' => 'Server Error'], 500)]);

    $this->artisan('panoro:nightly')->assertSuccessful();

    Exceptions::assertReported(fn (PanoroRequestFailed $e) => $e->status === 500);
    expect(PanAnalyticsDaily::sole()->impressions)->toBe(5)
        ->and(DB::table('pan_analytics')->count())->toBe(0);
});

it('names a read token as the reason when the push is refused, with the archive done', function () {
    Exceptions::fake();
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['message' => 'No.', 'code' => 'read_only_token'], 403)]);

    $this->artisan('panoro:nightly')
        ->expectsOutputToContain('PANORO_TOKEN is a read token and cannot send counters')
        ->assertSuccessful();

    expect(PanAnalyticsDaily::sole()->impressions)->toBe(5);
});

it('is scheduled once, daily at the configured archive time, without overlapping', function () {
    config(['panoro.archive_time' => '03:25']);
    app()->forgetInstance(Schedule::class);

    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'panoro:nightly'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('25 3 * * *')
        ->and($events->first()->withoutOverlapping)->toBeTrue();
});

it('falls back to 04:00 when the archive time is not a time of day', function (mixed $time) {
    config(['panoro.archive_time' => $time]);
    app()->forgetInstance(Schedule::class);

    $event = collect(app(Schedule::class)->events())
        ->sole(fn ($event) => str_contains((string) $event->command, 'panoro:nightly'));

    expect($event->expression)->toBe('0 4 * * *');
})->with(['soon', '25:00', '4', null]);
