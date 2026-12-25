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
     * How often one block is tried when Panoro throttles (429).
     */
    public const MAX_ATTEMPTS = 3;

    /**
     * The longest wait, in seconds, a `Retry-After` header can ask for.
     */
    public const MAX_RETRY_AFTER = 60;

    private const CONNECT_TIMEOUT = 5;

    private const TIMEOUT = 20;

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
     * Check the token. Returns the project as Panoro knows it.
     *
     * @return array{project: string, slug: string}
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
        ];
    }

    /**
     * Send one block of daily rows as absolute values; Panoro overwrites what it has for them.
     *
     * A throttled block waits for `Retry-After` and is tried again, up to
     * MAX_ATTEMPTS times. Every other failure ends the push at once: repeating
     * a rejected block would be rejected again, and a server error is left
     * for the next night.
     *
     * @param  list<array{date: string, name: string, impressions: int, hovers: int, clicks: int}>  $rows
     *
     * @throws PanoroRequestFailed
     */
    public function sendCounters(array $rows): void
    {
        for ($attempt = 1; ; $attempt++) {
            $response = $this->send(
                static fn (PendingRequest $request): Response => $request->post('api/v1/counters', ['rows' => $rows]),
            );

            if ($response->successful()) {
                return;
            }

            if ($response->status() !== 429 || $attempt >= self::MAX_ATTEMPTS) {
                throw $this->failure($response);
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

    private function failure(Response $response): PanoroRequestFailed
    {
        $status = $response->status();

        $reason = match (true) {
            $status === 401 => 'the token is missing, unknown or revoked',
            $status === 403 => 'the project is deactivated',
            $status === 422 => 'the data was rejected',
            $status === 429 => 'still throttled after '.self::MAX_ATTEMPTS.' attempts',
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
