<?php

namespace Panoro;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Panoro\Exceptions\PanoroRequestFailed;
use SensitiveParameter;

/**
 * Talks to the Panoro API with the project token.
 */
class PanoroClient
{
    /**
     * The kind of token that may send counters and read.
     */
    public const TOKEN_DELIVER = 'deliver';

    /**
     * The kind of token that may only read.
     */
    public const TOKEN_READ = 'read';

    /**
     * How often a push block or an export is tried when Panoro throttles (429).
     */
    public const MAX_ATTEMPTS = 3;

    /**
     * The longest wait, in seconds, a `Retry-After` header can ask for.
     */
    public const MAX_RETRY_AFTER = 60;

    private const CONNECT_TIMEOUT = 5;

    private const TIMEOUT = 20;

    /**
     * The `code` in a 403 that tells a read token from a deactivated project.
     */
    private const READ_ONLY_CODE = 'read_only_token';

    /**
     * The only file names taken from Panoro. No slashes, so none can point outside a folder.
     */
    private const EXPORT_DISPOSITION = '/;\s*filename="?(panoro-[a-z0-9-]+-\d{4}-\d{2}-\d{2}_\d{4}-\d{2}-\d{2}\.md)"?\s*(?:;|\z)/';

    public function __construct(
        private readonly string $baseUrl,
        #[SensitiveParameter] private readonly string $token,
    ) {}

    /**
     * Whether both the address and the token are set.
     */
    public function isConfigured(): bool
    {
        return $this->baseUrl !== '' && $this->token !== '';
    }

    /**
     * Check the token. Returns the project as Panoro knows it and the kind of the token.
     *
     * The kind is null when Panoro does not name it, as instances from before the kinds do.
     *
     * @return array{project: string, slug: string, token: self::TOKEN_*|null}
     *
     * @throws PanoroRequestFailed
     */
    public function ping(): array
    {
        $response = $this->send(static fn (PendingRequest $request): Response => $request->get('api/v1/ping'));

        if (! $response->successful()) {
            throw $this->failure($response);
        }

        return [
            'project' => (string) $response->json('project'),
            'slug' => (string) $response->json('slug'),
            'token' => match ($response->json('token')) {
                self::TOKEN_DELIVER => self::TOKEN_DELIVER,
                self::TOKEN_READ => self::TOKEN_READ,
                default => null,
            },
        ];
    }

    /**
     * Fetch the counters of a period as Markdown. Panoro fills in and checks the days (Y-m-d).
     *
     * The file name is null when Panoro sends none, or one that is not in the agreed form.
     *
     * @return array{markdown: string, filename: string|null}
     *
     * @throws PanoroRequestFailed
     */
    public function export(?string $from = null, ?string $to = null): array
    {
        $days = array_filter(['from' => $from, 'to' => $to], static fn (?string $day): bool => $day !== null);

        $response = $this->sendUnlessThrottled(
            static fn (PendingRequest $request): Response => $request->get('api/v1/export', $days),
        );

        // A wrong address may well answer 200 with some web page.
        if (! str_starts_with(strtolower($response->header('Content-Type')), 'text/markdown')) {
            throw new PanoroRequestFailed('The answer is not a Panoro export, check PANORO_URL', $response->status());
        }

        return [
            'markdown' => $response->body(),
            'filename' => preg_match(self::EXPORT_DISPOSITION, $response->header('Content-Disposition'), $match) === 1
                ? $match[1]
                : null,
        ];
    }

    /**
     * Send one block of daily rows as absolute values; Panoro overwrites what it has for them.
     *
     * @param  list<array{date: string, name: string, impressions: int, hovers: int, clicks: int}>  $rows
     *
     * @throws PanoroRequestFailed
     */
    public function sendCounters(array $rows): void
    {
        $this->sendUnlessThrottled(
            static fn (PendingRequest $request): Response => $request->post('api/v1/counters', ['rows' => $rows]),
        );
    }

    /**
     * Run one request and return its successful response.
     *
     * A throttled request waits for `Retry-After` and is tried again, up to
     * MAX_ATTEMPTS times. Every other failure is final: repeating a rejected
     * request would be rejected again, and a server error is left for a later run.
     *
     * @param  callable(PendingRequest): Response  $call
     *
     * @throws PanoroRequestFailed
     */
    private function sendUnlessThrottled(callable $call): Response
    {
        for ($attempt = 1; ; $attempt++) {
            $response = $this->send($call);

            if ($response->successful()) {
                return $response;
            }

            if ($response->status() !== 429 || $attempt >= self::MAX_ATTEMPTS) {
                throw $this->failure($response, $attempt);
            }

            Sleep::for($this->retryAfter($response))->seconds();
        }
    }

    /**
     * Run one request with timeouts on, so the app's scheduler cannot hang on Panoro.
     *
     * @param  callable(PendingRequest): Response  $call
     *
     * @throws PanoroRequestFailed
     */
    private function send(callable $call): Response
    {
        $request = Http::baseUrl(rtrim($this->baseUrl, '/'))
            ->withToken($this->token)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::TIMEOUT);

        try {
            return $call($request);
        } catch (ConnectionException $e) {
            throw new PanoroRequestFailed('Panoro could not be reached: '.$this->withoutToken($e->getMessage()));
        }
    }

    /**
     * The seconds to wait before the next attempt: `Retry-After`, at least 1, at most MAX_RETRY_AFTER.
     */
    private function retryAfter(Response $response): int
    {
        return max(1, min(self::MAX_RETRY_AFTER, (int) $response->header('Retry-After')));
    }

    private function failure(Response $response, int $attempts = 1): PanoroRequestFailed
    {
        $status = $response->status();

        $reason = match (true) {
            $status === 401 => 'the token is missing, unknown or revoked',
            $status === 403 && $response->json('code') === self::READ_ONLY_CODE => 'PANORO_TOKEN is a read token and cannot send counters, that needs the delivery token',
            $status === 403 => 'the project is deactivated',
            $status === 422 => 'the input was rejected',
            $status === 429 && $attempts === 1 => 'too many requests, try again in a minute',
            $status === 429 => "still throttled after {$attempts} attempts",
            $status >= 500 => 'server error',
            default => 'unexpected response',
        };

        $detail = $response->json('message');
        $detail = is_string($detail) && $detail !== ''
            ? ' ('.Str::limit($this->withoutToken($detail), 200).')'
            : '';

        return new PanoroRequestFailed("Panoro answered with HTTP {$status}: {$reason}{$detail}", $status);
    }

    /**
     * Guard against the token leaking through a message someone else wrote.
     */
    private function withoutToken(string $message): string
    {
        return $this->token === '' ? $message : str_replace($this->token, '[token]', $message);
    }
}
