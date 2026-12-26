<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Pan\PanConfiguration;
use Panoro\Tests\TestCase;

beforeEach(function () {
    Http::fake([TestCase::URL.'/api/v1/ping' => Http::response(['project' => 'Demo Project', 'slug' => 'demo-project'])]);
});

afterEach(function () {
    PanConfiguration::reset();
    PanConfiguration::databaseConnection(DB::getDefaultConnection());
});

/**
 * @return list<string>
 */
function eventNames(int $count): array
{
    return array_map(fn (int $number) => "event-{$number}", range(1, $count));
}

/**
 * @param  list<string>  $names
 */
function fillPanAnalytics(array $names, ?string $connection = null): void
{
    DB::connection($connection)->table('pan_analytics')->insert(array_map(fn (string $name) => ['name' => $name], $names));
}

it('passes with a complete setup and shows the project name', function () {
    $this->artisan('panoro:doctor')
        ->expectsOutputToContain('OK    Pan is installed and `pan_analytics` exists')
        ->expectsOutputToContain('OK    `pan_analytics_daily` exists')
        ->expectsOutputToContain('OK    panoro:nightly is scheduled (0 4 * * *, UTC)')
        ->expectsOutputToContain('OK    PANORO_TOKEN and PANORO_URL are set')
        ->expectsOutputToContain('OK    Panoro answers (project: Demo Project)')
        ->doesntExpectOutputToContain('The token may')
        ->doesntExpectOutputToContain('FAIL')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && $request->hasHeader('Authorization', 'Bearer '.TestCase::TOKEN));
});

it('names a missing token and skips the ping', function () {
    config(['panoro.token' => null]);

    $this->artisan('panoro:doctor')
        ->expectsOutputToContain('FAIL  PANORO_TOKEN and PANORO_URL are set')
        ->expectsOutputToContain('FAIL  Panoro answers')
        ->assertFailed();

    Http::assertNothingSent();
});

it('names a missing table', function (string $table, string $line) {
    Schema::drop($table);

    $this->artisan('panoro:doctor')
        ->expectsOutputToContain($line)
        ->doesntExpectOutputToContain('WARN')
        ->assertFailed();
})->with([
    ['pan_analytics', 'FAIL  Pan is installed and `pan_analytics` exists'],
    ['pan_analytics_daily', 'FAIL  `pan_analytics_daily` exists'],
]);

it('warns when `pan_analytics` is full, without failing', function (array $allowed) {
    PanConfiguration::allowedAnalytics($allowed);
    fillPanAnalytics(eventNames(50));

    $this->artisan('panoro:doctor')
        ->expectsOutputToContain('WARN  `pan_analytics` is full (50 names, limit 50) — names beyond the limit are not counted')
        ->doesntExpectOutputToContain('FAIL')
        ->assertSuccessful();
})->with([
    'every name allowed' => [[]],
    'an allowed name without a row' => [['event-1', 'event-new']],
]);

it('warns when more names are allowed than Pan stores, even with an empty table', function () {
    PanConfiguration::allowedAnalytics(eventNames(51));

    $this->artisan('panoro:doctor')
        ->expectsOutputToContain('WARN  Pan may count 51 names, but its limit is 50 — names beyond the limit are not counted')
        ->doesntExpectOutputToContain('FAIL')
        ->assertSuccessful();
});

it('does not warn while no name can be lost', function (int $stored, Closure $configure) {
    $configure();
    fillPanAnalytics(eventNames($stored));

    $this->artisan('panoro:doctor')
        ->doesntExpectOutputToContain('WARN')
        ->assertSuccessful();
})->with([
    'one row left' => [49, fn () => null],
    'full, every allowed name has its row' => [50, fn () => PanConfiguration::allowedAnalytics(eventNames(50))],
    'unlimited' => [60, fn () => PanConfiguration::unlimitedAnalytics()],
    'unlimited with a long allow-list' => [60, function () {
        PanConfiguration::unlimitedAnalytics();
        PanConfiguration::allowedAnalytics(eventNames(70));
    }],
]);

it('counts the names on the connection Pan uses', function () {
    config(['database.connections.pan' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    Schema::connection('pan')->create('pan_analytics', fn (Blueprint $table) => $table->string('name'));
    fillPanAnalytics(eventNames(50), 'pan');
    PanConfiguration::databaseConnection('pan');

    $this->artisan('panoro:doctor')
        ->expectsOutputToContain('WARN  `pan_analytics` is full (50 names, limit 50)');
});

it('names a rejected token', function () {
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['message' => 'Unauthenticated.'], 401)]);

    $this->artisan('panoro:doctor')
        ->expectsOutputToContain('FAIL  Panoro answers — Panoro answered with HTTP 401: the token is missing, unknown or revoked')
        ->assertFailed();
});

it('shows the kind of the token and passes with either', function (string $kind, string $line, string $summary) {
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['project' => 'Demo Project', 'slug' => 'demo-project', 'token' => $kind])]);

    $this->artisan('panoro:doctor')
        ->expectsOutputToContain($line)
        ->expectsOutputToContain($summary)
        ->assertSuccessful();
})->with([
    ['deliver', 'OK    The token may send and read', 'scheduler must be running for the nightly push'],
    ['read', 'OK    The token may only read: panoro:export works, panoro:push is refused', 'Sending counters needs the delivery token'],
]);

it('does not claim several attempts when the ping is throttled', function () {
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['message' => 'Too Many Attempts.'], 429)]);

    $this->artisan('panoro:doctor')
        ->expectsOutputToContain('HTTP 429: too many requests, try again in a minute')
        ->assertFailed();

    Http::assertSentCount(1);
});

it('fails when Panoro is disabled or the archive time is invalid', function (array $config, string $line) {
    config($config);

    $this->artisan('panoro:doctor')
        ->expectsOutputToContain($line)
        ->assertFailed();
})->with([
    [['panoro.enabled' => false], 'FAIL  Panoro is enabled'],
    [['panoro.archive_time' => 'soon'], 'PANORO_ARCHIVE_TIME is not a time like 04:00'],
]);
