<?php

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Panoro\Tests\TestCase;

beforeEach(function () {
    Http::fake([TestCase::URL.'/api/v1/ping' => Http::response(['project' => 'Demo Project', 'slug' => 'demo-project'])]);
});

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
        ->assertFailed();
})->with([
    ['pan_analytics', 'FAIL  Pan is installed and `pan_analytics` exists'],
    ['pan_analytics_daily', 'FAIL  `pan_analytics_daily` exists'],
]);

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
