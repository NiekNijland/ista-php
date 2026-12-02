<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Support;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use NiekNijland\Ista\Exception\GoneException;
use NiekNijland\Ista\Exception\HttpException;
use NiekNijland\Ista\Exception\NotFoundException;
use NiekNijland\Ista\Exception\NotReadyException;
use NiekNijland\Ista\Exception\RateLimitException;
use NiekNijland\Ista\Exception\RequestLimitException;
use NiekNijland\Ista\Exception\TransportException;
use Psr\Http\Message\ResponseInterface;

/**
 * Shared transport: browser headers, inter-operation delay, retry with exponential backoff, Retry-After handling,
 * redirects, per-host session cookies, request window and stats.
 */
class HttpTransport
{
    private const int MAX_REDIRECTS = 5;

    private const int MAX_RETRY_AFTER_MILLISECONDS = 60_000;

    private int $operationCount = 0;

    private int $requestCount = 0;

    private int $successCount = 0;

    private int $failureCount = 0;

    private int $contentFailureCount = 0;

    private int $retryCount = 0;

    private int $sessionResetCount = 0;

    private ?float $lastRequestAt = null;

    private float $totalSleepMs = 0.0;

    private readonly ClockInterface $clock;

    private readonly CookieStore $cookies;

    /**
     * @param  array<string, string>  $defaultHeaders  Merged over the browser headers.
     */
    public function __construct(
        private readonly ClientInterface $httpClient,
        private readonly int $maxRetries = 0,
        private readonly int $retryDelayMilliseconds = 200,
        private readonly array $defaultHeaders = [],
        ?ClockInterface $clock = null,
        private readonly int $requestDelayMilliseconds = 0,
        private readonly int $requestDelayJitterMilliseconds = 0,
        private readonly int $maxRequestsPerWindow = 0,
        private readonly ?string $proxyUrl = null,
        private readonly float $timeoutSeconds = 10.0,
    ) {
        $this->clock = $clock ?? new SystemClock;
        $this->cookies = new CookieStore;
    }

    /**
     * @throws HttpException
     * @throws TransportException
     * @throws RequestLimitException
     */
    public function send(TransportRequest $request): TransportResponse
    {
        $this->applyRequestDelay();
        $this->operationCount++;

        $attempt = 0;
        $redirectCount = 0;

        while (true) {
            $attempt++;

            $this->trackRequestAttempt();

            try {
                $response = $this->httpClient->request(
                    $request->method,
                    $request->url,
                    $this->requestOptions($request),
                );
            } catch (GuzzleException $exception) {
                if ($request->retry && $this->shouldRetryAttempt($attempt)) {
                    $this->retryCount++;
                    $this->applyRetryDelay($attempt);

                    continue;
                }

                $this->failureCount++;

                throw new TransportException(
                    sprintf('Ista %s request failed: %s', $request->step, $this->sanitize($exception->getMessage())),
                    $request->step,
                    $request->hasBody() ? null : $exception,
                );
            }

            $this->cookies->capture($request->url, $this->setCookieHeaders($response), $this->clock->now());

            $statusCode = $response->getStatusCode();

            if ($this->isRedirectStatusCode($statusCode)) {
                $location = trim($response->getHeaderLine('Location'));

                if ($location === '') {
                    $this->failureCount++;

                    throw new HttpException(
                        sprintf('Ista %s request was redirected (HTTP %d) without a Location header.', $request->step, $statusCode),
                        $statusCode,
                        $request->step,
                    );
                }

                if ($redirectCount >= self::MAX_REDIRECTS) {
                    $this->failureCount++;

                    throw new HttpException(
                        sprintf('Ista %s request exceeded the redirect limit of %d.', $request->step, self::MAX_REDIRECTS),
                        $statusCode,
                        $request->step,
                    );
                }

                $request = $request->redirectedTo(
                    (string) UriResolver::resolve(new Uri($request->url), new Uri($location)),
                    $statusCode,
                );
                $redirectCount++;
                $attempt = 0;

                continue;
            }

            if ($request->retry && $this->shouldRetryStatusCode($statusCode) && $this->shouldRetryAttempt($attempt)) {
                if ($statusCode === 403) {
                    $this->resetSession();
                }

                $this->retryCount++;
                $this->applyRetryDelay($attempt, $this->retryAfterMilliseconds($statusCode, $response));

                continue;
            }

            if ($statusCode >= 200 && $statusCode < 300) {
                $this->successCount++;

                return new TransportResponse($statusCode, (string) $response->getBody(), $request->url);
            }

            if ($statusCode >= 500) {
                $this->failureCount++;
            } else {
                $this->contentFailureCount++;
            }

            throw $this->statusException($request, $statusCode, $response);
        }
    }

    /**
     * Counts a retry that happened above the transport, such as the single re-login after an expired token.
     */
    public function recordRetry(): void
    {
        $this->retryCount++;
    }

    public function now(): float
    {
        return $this->clock->now();
    }

    /**
     * @return array<string, array<string, array{value: string, path: string}>>
     */
    public function exportCookies(): array
    {
        return $this->cookies->toArray();
    }

    /**
     * @param  array<string, array<string, array{value: string, path: string}>>  $cookies
     */
    public function importCookies(array $cookies): void
    {
        $this->cookies->replaceWith($cookies);
    }

    public function sleepMilliseconds(int $milliseconds): void
    {
        if ($milliseconds <= 0) {
            return;
        }

        $this->clock->sleepMilliseconds($milliseconds);
        $this->totalSleepMs += $milliseconds;
    }

    /**
     * @return array{
     *     requests: int,
     *     successes: int,
     *     failures: int,
     *     content_failures: int,
     *     retries: int,
     *     session_resets: int,
     *     last_request_at: ?float,
     *     total_sleep_ms: float,
     * }
     */
    public function getStats(): array
    {
        return [
            'requests' => $this->requestCount,
            'successes' => $this->successCount,
            'failures' => $this->failureCount,
            'content_failures' => $this->contentFailureCount,
            'retries' => $this->retryCount,
            'session_resets' => $this->sessionResetCount,
            'last_request_at' => $this->lastRequestAt,
            'total_sleep_ms' => $this->totalSleepMs,
        ];
    }

    public function resetStats(): void
    {
        $this->operationCount = 0;
        $this->requestCount = 0;
        $this->successCount = 0;
        $this->failureCount = 0;
        $this->contentFailureCount = 0;
        $this->retryCount = 0;
        $this->sessionResetCount = 0;
        $this->lastRequestAt = null;
        $this->totalSleepMs = 0.0;
    }

    public function resetSession(): void
    {
        $this->cookies->clear();
        $this->sessionResetCount++;
    }

    private function statusException(TransportRequest $request, int $statusCode, ResponseInterface $response): HttpException
    {
        $message = sprintf('Ista %s request failed with HTTP %d.', $request->step, $statusCode);

        return match ($statusCode) {
            425 => new NotReadyException($message, $request->step, $this->readRetryAfterSeconds($response)),
            429 => new RateLimitException($message, $request->step, $this->readRetryAfterSeconds($response)),
            410 => new GoneException($message, $statusCode, $request->step),
            404 => new NotFoundException($message, $statusCode, $request->step),
            default => new HttpException($message, $statusCode, $request->step),
        };
    }

    private function isRedirectStatusCode(int $statusCode): bool
    {
        return in_array($statusCode, [301, 302, 303, 307, 308], true);
    }

    private function shouldRetryStatusCode(int $statusCode): bool
    {
        return $statusCode === 403 || $statusCode === 429 || $statusCode >= 500;
    }

    private function shouldRetryAttempt(int $attempt): bool
    {
        return $attempt <= $this->maxRetries;
    }

    private function applyRetryDelay(int $attempt, int $retryAfterMilliseconds = 0): void
    {
        $delayMilliseconds = 0;

        if ($this->retryDelayMilliseconds > 0) {
            $baseDelay = (int) ($this->retryDelayMilliseconds * (2 ** ($attempt - 1)));
            $jitter = (int) ($baseDelay * 0.25);
            $delayMilliseconds = max(0, $baseDelay + random_int(-$jitter, $jitter));
        }

        $this->sleepMilliseconds(max($delayMilliseconds, $retryAfterMilliseconds));
    }

    private function retryAfterMilliseconds(int $statusCode, ResponseInterface $response): int
    {
        if ($statusCode !== 429 && $statusCode !== 503) {
            return 0;
        }

        $seconds = $this->readRetryAfterSeconds($response);

        if ($seconds === null) {
            return 0;
        }

        return min($seconds * 1000, self::MAX_RETRY_AFTER_MILLISECONDS);
    }

    private function readRetryAfterSeconds(ResponseInterface $response): ?int
    {
        $value = trim($response->getHeaderLine('Retry-After'));

        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            return (int) $value;
        }

        $timestamp = strtotime($value);

        if ($timestamp === false) {
            return null;
        }

        return max(0, (int) ceil($timestamp - $this->clock->now()));
    }

    private function applyRequestDelay(): void
    {
        if ($this->operationCount === 0 || $this->requestDelayMilliseconds === 0) {
            return;
        }

        $this->sleepMilliseconds(
            $this->requestDelayMilliseconds + random_int(0, $this->requestDelayJitterMilliseconds),
        );
    }

    private function trackRequestAttempt(): void
    {
        $this->requestCount++;
        $this->lastRequestAt = $this->clock->now();

        if ($this->maxRequestsPerWindow > 0 && $this->requestCount > $this->maxRequestsPerWindow) {
            $this->failureCount++;

            throw new RequestLimitException(
                'Ista request window limit exceeded; call resetStats() before sending more requests.',
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function requestOptions(TransportRequest $request): array
    {
        $headers = BrowserHeaders::for($request, $this->defaultHeaders);

        $cookieHeader = $this->cookies->headerFor($request->url);

        if ($cookieHeader !== null) {
            $headers['Cookie'] = $cookieHeader;
        }

        $options = [
            'headers' => $headers,
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => $this->timeoutSeconds,
        ];

        if ($request->formParams !== null) {
            $options['form_params'] = $request->formParams;
        }

        if ($request->jsonPayload === []) {
            $options['body'] = '{}';
        } elseif ($request->jsonPayload !== null) {
            $options['json'] = $request->jsonPayload;
        }

        if ($this->proxyUrl !== null) {
            $options['proxy'] = $this->proxyUrl;
        }

        return $options;
    }

    /**
     * @return list<string>
     */
    private function setCookieHeaders(ResponseInterface $response): array
    {
        return array_values($response->getHeader('Set-Cookie'));
    }

    /**
     * Transport error messages echo the request URL, which for the login flow holds one-time session parameters.
     */
    private function sanitize(string $message): string
    {
        return (string) preg_replace('~(https?://[^\s?#"\'<>)]+)[?#][^\s"\'<>)]*~i', '$1', $message);
    }
}
