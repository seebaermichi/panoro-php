<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Panoro\Exceptions\PanoroRequestFailed;
use Panoro\Tests\TestCase;

beforeEach(function () {
    $this->travelTo('2026-03-10 04:00:00');
});

function fakePanoro(): void
{
    Http::fake(['*' => Http::response(['project' => 'Demo Project', 'received' => 1])]);
}

/**
 * The (date, name) pairs of every row sent, over all requests.
 *
 * @return list<string>
 */
function sentRows(): array
{
    return Http::recorded()
        ->flatMap(fn (array $pair) => $pair[0]['rows'])
        ->map(fn (array $row) => "{$row['date']} {$row['name']}")
        ->all();
}

it('sends the last 7 days as absolute values with the bearer token', function () {
    fakePanoro();
    archived('2026-03-02', 'too-old', 9, 9, 9);
    archived('2026-03-03', 'signup-button', 120, 40, 7);
    archived('2026-03-09', 'signup-button', 80, 12, 3);
    archived('2026-03-09', 'Pricing_Buy', 5, 0, 0);

    $this->artisan('panoro:push')->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) {
        return $request->method() === 'POST'
            && $request->url() === TestCase::URL.'/api/v1/counters'
            && $request->hasHeader('Authorization', 'Bearer '.TestCase::TOKEN)
            && $request->hasHeader('Accept', 'application/json')
            && $request->data() === ['rows' => [
                ['date' => '2026-03-03', 'name' => 'signup-button', 'impressions' => 120, 'hovers' => 40, 'clicks' => 7],
                ['date' => '2026-03-09', 'name' => 'signup-button', 'impressions' => 80, 'hovers' => 12, 'clicks' => 3],
                ['date' => '2026-03-09', 'name' => 'Pricing_Buy', 'impressions' => 5, 'hovers' => 0, 'clicks' => 0],
            ]];
    });
});

it('reaches back as many days as push_days says', function () {
    fakePanoro();
    config(['panoro.push_days' => 2]);
    archived('2026-03-07', 'a');
    archived('2026-03-08', 'a');
    archived('2026-03-10', 'a');

    $this->artisan('panoro:push')->assertSuccessful();

    expect(sentRows())->toBe(['2026-03-08 a', '2026-03-10 a']);
});

it('tolerates a trailing slash in the address', function () {
    fakePanoro();
    config(['panoro.base_url' => TestCase::URL.'/']);
    archived('2026-03-09', 'a');

    $this->artisan('panoro:push')->assertSuccessful();

    Http::assertSent(fn (Request $request) => $request->url() === TestCase::URL.'/api/v1/counters');
});

it('sends more than 1000 rows in several blocks', function () {
    fakePanoro();
    $rows = [];
    foreach (range(1, 2500) as $i) {
        $rows[] = ['date' => '2026-03-09', 'name' => "event-{$i}", 'impressions' => $i, 'hovers' => 0, 'clicks' => 0];
    }
    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('pan_analytics_daily')->insert($chunk);
    }

    $this->artisan('panoro:push')
        ->expectsOutputToContain('Sent 2500 row(s) from 2026-03-03 to 2026-03-10 in 3 request(s).')
        ->assertSuccessful();

    $sizes = Http::recorded()->map(fn (array $pair) => count($pair[0]['rows']))->all();
    expect($sizes)->toBe([1000, 1000, 500])
        ->and(array_unique(sentRows()))->toHaveCount(2500);
});

it('leaves out rows with invalid names, sends the rest and says how many it left out', function () {
    fakePanoro();
    archived('2026-03-09', 'valid-name_1');
    archived('2026-03-09', 'has space');
    archived('2026-03-09', 'umlaut-ä');
    archived('2026-03-09', 'dot.name');
    archived('2026-03-09', "newline\n");
    archived('2026-03-09', str_repeat('a', 255));

    $this->artisan('panoro:push')
        ->expectsOutputToContain('Left out 4 row(s)')
        ->assertSuccessful();

    expect(sentRows())->toBe(['2026-03-09 valid-name_1', '2026-03-09 '.str_repeat('a', 255)]);
});

it('makes no request when every row is left out or there is nothing to send', function () {
    fakePanoro();
    archived('2026-03-09', 'has space');

    $this->artisan('panoro:push')->assertSuccessful();

    Http::assertNothingSent();
});

it('does not retry, reports and leaves the archive alone on a final failure', function (int $status) {
    Exceptions::fake();
    Http::fake(['*' => Http::response(['message' => 'No.'], $status)]);
    archived('2026-03-08', 'a', 3, 2, 1);
    archived('2026-03-09', 'a', 6, 5, 4);
    $before = archiveRows();

    $this->artisan('panoro:push')
        ->expectsOutputToContain("Push failed: Panoro answered with HTTP {$status}")
        ->assertFailed();

    Http::assertSentCount(1);
    Exceptions::assertReported(fn (PanoroRequestFailed $e) => $e->status === $status);
    expect(archiveRows())->toBe($before);
})->with([401, 403, 422, 500]);

it('names a read token as the reason and leaves the archive alone', function () {
    Exceptions::fake();
    Http::fake(['*' => Http::response(['message' => 'Dieses Token darf nur lesen, nicht liefern.', 'code' => 'read_only_token'], 403)]);
    archived('2026-03-09', 'a', 6, 5, 4);
    $before = archiveRows();

    $this->artisan('panoro:push')
        ->expectsOutputToContain('PANORO_TOKEN is a read token and cannot send counters')
        ->doesntExpectOutputToContain('deactivated')
        ->assertFailed();

    Http::assertSentCount(1);
    Exceptions::assertReported(fn (PanoroRequestFailed $e) => $e->status === 403);
    expect(archiveRows())->toBe($before);
});

it('stops at the first failing block', function () {
    Exceptions::fake();
    Http::fake(['*' => Http::sequence()->push(['received' => 1000])->push(['message' => 'Server Error'], 503)]);
    foreach (array_chunk(range(1, 2500), 500) as $chunk) {
        DB::table('pan_analytics_daily')->insert(array_map(
            fn (int $i) => ['date' => '2026-03-09', 'name' => "event-{$i}", 'impressions' => 1],
            $chunk,
        ));
    }

    $this->artisan('panoro:push')->assertFailed();

    Http::assertSentCount(2);
});

it('reports a connection failure without retrying', function () {
    Exceptions::fake();
    Http::fake(fn () => throw new ConnectionException('Connection refused'));
    archived('2026-03-09', 'a');

    $this->artisan('panoro:push')
        ->expectsOutputToContain('Push failed: Panoro could not be reached: Connection refused')
        ->assertFailed();

    Exceptions::assertReported(fn (PanoroRequestFailed $e) => $e->status === null);
});

it('waits for Retry-After when throttled and sends the block again', function () {
    Sleep::fake();
    Http::fake(['*' => Http::sequence()
        ->push(['message' => 'Too Many Attempts.'], 429, ['Retry-After' => '7'])
        ->push(['project' => 'Demo Project', 'received' => 1]),
    ]);
    archived('2026-03-09', 'a');

    $this->artisan('panoro:push')->assertSuccessful();

    Http::assertSentCount(2);
    Sleep::assertSequence([Sleep::for(7)->seconds()]);
});

it('waits at most 60 seconds and gives up after 3 attempts', function () {
    Sleep::fake();
    Exceptions::fake();
    Http::fake(['*' => Http::response(['message' => 'Too Many Attempts.'], 429, ['Retry-After' => '600'])]);
    archived('2026-03-09', 'a');

    $this->artisan('panoro:push')
        ->expectsOutputToContain('still throttled after 3 attempts')
        ->assertFailed();

    Http::assertSentCount(3);
    Sleep::assertSequence([Sleep::for(60)->seconds(), Sleep::for(60)->seconds()]);
    Exceptions::assertReported(fn (PanoroRequestFailed $e) => $e->status === 429);
});

it('sends nothing and does not fail without a token or an address', function (string $key) {
    fakePanoro();
    config([$key => null]);
    archived('2026-03-09', 'a');

    $this->artisan('panoro:push')
        ->expectsOutputToContain('nothing sent')
        ->assertSuccessful();

    Http::assertNothingSent();
})->with(['panoro.token', 'panoro.base_url']);

it('limits the range with --from and --to', function () {
    fakePanoro();
    archived('2026-01-31', 'a');
    archived('2026-02-01', 'a');
    archived('2026-02-15', 'a');
    archived('2026-02-28', 'a');
    archived('2026-03-01', 'a');

    $this->artisan('panoro:push', ['--from' => '2026-02-01', '--to' => '2026-02-28'])->assertSuccessful();

    expect(sentRows())->toBe(['2026-02-01 a', '2026-02-15 a', '2026-02-28 a']);
});

it('sends everything from --from until today when --to is missing', function () {
    fakePanoro();
    archived('2025-12-31', 'a');
    archived('2026-01-01', 'a');
    archived('2026-03-10', 'a');

    $this->artisan('panoro:push', ['--from' => '2026-01-01'])->assertSuccessful();

    expect(sentRows())->toBe(['2026-01-01 a', '2026-03-10 a']);
});

it('rejects a range that is not made of dates or runs backwards', function (array $options) {
    fakePanoro();
    archived('2026-03-09', 'a');

    $this->artisan('panoro:push', $options)->assertFailed();

    Http::assertNothingSent();
})->with([
    'not a date' => [['--from' => 'yesterday']],
    'impossible date' => [['--to' => '2026-02-30']],
    'backwards' => [['--from' => '2026-03-09', '--to' => '2026-03-01']],
]);

it('keeps the token out of the output and out of the reported exception', function (Closure $fake) {
    Exceptions::fake();
    $fake();
    archived('2026-03-09', 'a');

    Artisan::call('panoro:push');
    Artisan::call('panoro:doctor');

    expect(Artisan::output())->not->toContain(TestCase::TOKEN)->not->toContain('pnr_');
    Exceptions::assertReported(function (PanoroRequestFailed $e) {
        return ! str_contains($e->getMessage().$e->getTraceAsString(), 'pnr_');
    });
    Exceptions::assertReportedCount(1);
})->with([
    'rejected, echoing the token' => [fn () => Http::fake(['*' => Http::response(['message' => 'Bad token '.TestCase::TOKEN], 401)])],
    'unreachable, echoing the token' => [fn () => Http::fake(fn () => throw new ConnectionException('Failed with Bearer '.TestCase::TOKEN))],
]);
