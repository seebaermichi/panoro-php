<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Panoro\Tests\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;

const EXPORT_NAME = 'panoro-demo-project-2026-02-08_2026-03-09.md';

// Tags and a backslash the console would interpret, umlauts, and no newline at the end.
const EXPORT_BODY = "# Demo Project\n\n<info>kein Format</info> <error>x</error> \\<b> für Größe\n\n| a | b |";

beforeEach(function () {
    $this->folder = sys_get_temp_dir().'/panoro-export-'.uniqid();
    File::makeDirectory($this->folder);
    $this->app->useStoragePath($this->folder.'/storage');
});

afterEach(function () {
    File::deleteDirectory($this->folder);
});

function fakeExport(?string $disposition = 'attachment; filename='.EXPORT_NAME, string $contentType = 'text/markdown; charset=UTF-8'): void
{
    Http::fake([TestCase::URL.'/api/v1/export*' => Http::response(EXPORT_BODY, 200, array_filter([
        'Content-Type' => $contentType,
        'Content-Disposition' => $disposition,
    ]))]);
}

/**
 * Every file below the test's folder, relative to it.
 *
 * @return list<string>
 */
function writtenFiles(string $folder): array
{
    return array_values(array_map(fn ($file) => $file->getRelativePathname(), File::allFiles($folder, true)));
}

/**
 * Run the command with standard and error output apart, as a shell sees them.
 *
 * @param  array<string, string>  $options
 * @return array{exit: int, stdout: string, stderr: string}
 */
function runExport(array $options): array
{
    $output = new class extends BufferedOutput implements ConsoleOutputInterface
    {
        public OutputInterface $errors;

        public function getErrorOutput(): OutputInterface
        {
            return $this->errors ??= new BufferedOutput;
        }

        public function setErrorOutput(OutputInterface $error): void
        {
            $this->errors = $error;
        }

        public function section(): ConsoleSectionOutput
        {
            throw new LogicException('Not used.');
        }
    };

    $exit = Artisan::call('panoro:export', $options, $output);

    return ['exit' => $exit, 'stdout' => $output->fetch(), 'stderr' => $output->getErrorOutput()->fetch()];
}

it('writes the export under the name Panoro gives it to storage/app/panoro', function (string $disposition) {
    fakeExport($disposition);

    $this->artisan('panoro:export')
        ->expectsOutput("Export written to {$this->folder}/storage/app/panoro/".EXPORT_NAME)
        ->assertSuccessful();

    expect(writtenFiles($this->folder))->toBe(['storage/app/panoro/'.EXPORT_NAME])
        ->and(File::get($this->folder.'/storage/app/panoro/'.EXPORT_NAME))->toBe(EXPORT_BODY);
    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && $request->url() === TestCase::URL.'/api/v1/export'
        && $request->hasHeader('Accept', 'application/json')
        && $request->hasHeader('Authorization', 'Bearer '.TestCase::TOKEN));
})->with([
    'plain' => ['attachment; filename='.EXPORT_NAME],
    'quoted' => ['attachment; filename="'.EXPORT_NAME.'"'],
]);

it('asks for the given days', function (array $options, string $query) {
    fakeExport();

    $this->artisan('panoro:export', $options)->assertSuccessful();

    Http::assertSent(fn (Request $request) => $request->url() === TestCase::URL.'/api/v1/export'.$query);
})->with([
    'both' => [['--from' => '2026-02-01', '--to' => '2026-02-28'], '?from=2026-02-01&to=2026-02-28'],
    'only --to, --from empty' => [['--from' => '', '--to' => '2026-02-28'], '?to=2026-02-28'],
]);

it('writes to the file named with --output', function () {
    fakeExport(disposition: null);

    $this->artisan('panoro:export', ['--output' => $this->folder.'/numbers.md'])->assertSuccessful();

    expect(writtenFiles($this->folder))->toBe(['numbers.md'])
        ->and(File::get($this->folder.'/numbers.md'))->toBe(EXPORT_BODY);
});

it('prints exactly the export and writes no file with --output=-', function () {
    fakeExport();

    expect(runExport(['--output' => '-']))->toBe(['exit' => 0, 'stdout' => EXPORT_BODY, 'stderr' => ''])
        ->and(writtenFiles($this->folder))->toBe([]);
});

it('writes nothing under a file name that is not in the agreed form', function (?string $disposition) {
    fakeExport($disposition);

    $result = runExport([]);

    expect($result['exit'])->toBe(1)
        ->and($result['stderr'])->toContain('Panoro sent no usable file name')
        ->and(writtenFiles($this->folder))->toBe([]);
})->with([
    'missing' => [null],
    'path upwards' => ['attachment; filename=../../.env'],
    'path upwards before a valid name' => ['attachment; filename="../'.EXPORT_NAME.'"'],
    'path upwards inside a valid name' => ['attachment; filename=panoro-x/../../y-2026-02-08_2026-03-09.md'],
    'other extension' => ['attachment; filename=panoro-demo-2026-02-08_2026-03-09.md.php'],
]);

it('fails on the error output only and writes no file when Panoro refuses', function (int $status, string $reason, array $options) {
    Http::fake(['*' => Http::response(['message' => 'No <info>way</info>.'], $status)]);

    $result = runExport($options);

    expect($result)->toMatchArray(['exit' => 1, 'stdout' => ''])
        ->and($result['stderr'])->toContain("Export failed: Panoro answered with HTTP {$status}: {$reason} (No <info>way</info>.)")
        ->and(writtenFiles($this->folder))->toBe([]);
    Http::assertSentCount(1);
})->with([
    [401, 'the token is missing, unknown or revoked'],
    [403, 'the project is deactivated'],
    [422, 'the input was rejected'],
    [500, 'server error'],
])->with([
    'default file' => [[]],
    'standard output' => [['--output' => '-']],
]);

it('rejects an answer that is not Markdown', function () {
    fakeExport(contentType: 'text/html; charset=UTF-8');

    $result = runExport(['--output' => '-']);

    expect($result)->toMatchArray(['exit' => 1, 'stdout' => ''])
        ->and($result['stderr'])->toContain('The answer is not a Panoro export, check PANORO_URL');
});

it('waits for Retry-After when throttled and asks again', function () {
    Sleep::fake();
    Http::fake(['*' => Http::sequence()
        ->push(['message' => 'Too Many Attempts.'], 429, ['Retry-After' => '7'])
        ->push(EXPORT_BODY, 200, ['Content-Type' => 'text/markdown; charset=UTF-8']),
    ]);

    expect(runExport(['--output' => '-'])['stdout'])->toBe(EXPORT_BODY);

    Sleep::assertSequence([Sleep::for(7)->seconds()]);
});

it('says so when the file cannot be written', function () {
    fakeExport();

    $result = runExport(['--output' => $this->folder.'/missing/numbers.md']);

    expect($result)->toMatchArray(['exit' => 1, 'stdout' => ''])
        ->and($result['stderr'])->toContain('The export could not be written')
        ->and(writtenFiles($this->folder))->toBe([]);
});

it('fails without a request when the token or the address is missing', function (string $key) {
    fakeExport();
    config([$key => null]);

    $result = runExport([]);

    expect($result['exit'])->toBe(1)
        ->and($result['stderr'])->toContain('PANORO_TOKEN or PANORO_URL is not set');
    Http::assertNothingSent();
})->with(['panoro.token', 'panoro.base_url']);

it('works while archive and push are switched off', function () {
    fakeExport();
    config(['panoro.enabled' => false]);

    expect(runExport(['--output' => '-'])['stdout'])->toBe(EXPORT_BODY);
});

it('keeps the token out of every output', function (Closure $fake) {
    $fake();

    $result = runExport([]);

    expect($result['stderr'])->toContain('[token]')
        ->and($result['stdout'].$result['stderr'])->not->toContain('pnr_');
})->with([
    'rejected, echoing the token' => [fn () => Http::fake(['*' => Http::response(['message' => 'Bad token '.TestCase::TOKEN], 401)])],
    'unreachable, echoing the token' => [fn () => Http::fake(fn () => throw new ConnectionException('Failed with Bearer '.TestCase::TOKEN))],
]);
