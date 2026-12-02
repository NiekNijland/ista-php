<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Tests\Unit\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use NiekNijland\Ista\Exception\GoneException;
use NiekNijland\Ista\Exception\HttpException;
use NiekNijland\Ista\Exception\NotFoundException;
use NiekNijland\Ista\Exception\RateLimitException;
use NiekNijland\Ista\Exception\RequestLimitException;
use NiekNijland\Ista\Exception\TransportException;
use NiekNijland\Ista\Support\HttpTransport;
use NiekNijland\Ista\Support\TransportRequest;
use NiekNijland\Ista\Testing\FakeClock;
use PHPUnit\Framework\TestCase;

class HttpTransportTest extends TestCase
{
    /**
     * @param  array<int, array<string, mixed>>  $history
     * @param  array<string, string>  $defaultHeaders
     */
    private function transport(MockHandler $mock, FakeClock $clock, array &$history = [], int $maxRetries = 0, int $retryDelay = 0, int $requestDelay = 0, int $jitter = 0, int $window = 0, array $defaultHeaders = [], ?string $proxy = null): HttpTransport
    {
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        return new HttpTransport(
            new Client(['handler' => $stack]),
            maxRetries: $maxRetries,
            retryDelayMilliseconds: $retryDelay,
            defaultHeaders: $defaultHeaders,
            clock: $clock,
            requestDelayMilliseconds: $requestDelay,
            requestDelayJitterMilliseconds: $jitter,
            maxRequestsPerWindow: $window,
            proxyUrl: $proxy,
        );
    }

    private function get(string $url = 'https://mijn.ista.nl/x'): TransportRequest
    {
        return TransportRequest::navigate($url, 'test step');
    }

    public function test_success_is_counted_and_returns_the_body(): void
    {
        $clock = new FakeClock(500.0);
        $transport = $this->transport(new MockHandler([new Response(200, [], 'body')]), $clock);

        $response = $transport->send($this->get());

        $this->assertSame('body', $response->body);
        $this->assertSame(200, $response->statusCode);
        $this->assertSame([
            'requests' => 1,
            'successes' => 1,
            'failures' => 0,
            'content_failures' => 0,
            'retries' => 0,
            'session_resets' => 0,
            'last_request_at' => 500.0,
            'total_sleep_ms' => 0.0,
        ], $transport->getStats());
    }

    public function test_5xx_is_retried_with_exponential_backoff_and_jitter_bounds(): void
    {
        $clock = new FakeClock;
        $transport = $this->transport(new MockHandler([new Response(500), new Response(502), new Response(200, [], 'ok')]), $clock, maxRetries: 3, retryDelay: 1000);

        $this->assertSame('ok', $transport->send($this->get())->body);

        $sleeps = $clock->getSleepCalls();
        $this->assertCount(2, $sleeps);
        $this->assertGreaterThanOrEqual(750, $sleeps[0]);
        $this->assertLessThanOrEqual(1250, $sleeps[0]);
        $this->assertGreaterThanOrEqual(1500, $sleeps[1]);
        $this->assertLessThanOrEqual(2500, $sleeps[1]);
        $this->assertSame(2, $transport->getStats()['retries']);
        $this->assertSame(3, $transport->getStats()['requests']);
        $this->assertSame(1, $transport->getStats()['successes']);
    }

    public function test_exhausted_retries_throw_http_exception_and_count_a_failure(): void
    {
        $transport = $this->transport(new MockHandler([new Response(500), new Response(500)]), new FakeClock, maxRetries: 1);

        try {
            $transport->send($this->get());
            $this->fail('Expected an HttpException');
        } catch (HttpException $e) {
            $this->assertSame(500, $e->statusCode);
            $this->assertSame('test step', $e->step);
            $this->assertSame('Ista test step request failed with HTTP 500.', $e->getMessage());
        }

        $this->assertSame(1, $transport->getStats()['failures']);
        $this->assertSame(1, $transport->getStats()['retries']);
    }

    public function test_retry_after_seconds_wins_over_backoff_and_is_capped(): void
    {
        $clock = new FakeClock;
        $transport = $this->transport(new MockHandler([new Response(429, ['Retry-After' => '7']), new Response(503, ['Retry-After' => '999']), new Response(200)]), $clock, maxRetries: 3, retryDelay: 100);

        $transport->send($this->get());

        $this->assertSame(7000, $clock->getSleepCalls()[0]);
        $this->assertSame(60000, $clock->getSleepCalls()[1]);
    }

    public function test_retry_after_http_date_is_resolved_against_the_clock(): void
    {
        $clock = new FakeClock((float) strtotime('Wed, 21 Oct 2026 07:28:00 GMT'));
        $transport = $this->transport(new MockHandler([new Response(503, ['Retry-After' => 'Wed, 21 Oct 2026 07:28:10 GMT']), new Response(200)]), $clock, maxRetries: 1);

        $transport->send($this->get());

        $this->assertSame([10000], $clock->getSleepCalls());
    }

    public function test_retry_after_is_ignored_for_other_status_codes(): void
    {
        $clock = new FakeClock;
        $transport = $this->transport(new MockHandler([new Response(500, ['Retry-After' => '30']), new Response(200)]), $clock, maxRetries: 1);

        $transport->send($this->get());

        $this->assertSame([], $clock->getSleepCalls());
    }

    public function test_403_resets_the_session_before_the_retry(): void
    {
        $history = [];
        $transport = $this->transport(new MockHandler([
            new Response(200, ['Set-Cookie' => 'a=1; Path=/']),
            new Response(403),
            new Response(200),
        ]), new FakeClock, $history, maxRetries: 1);

        $transport->send($this->get());
        $transport->send($this->get());

        $this->assertSame('a=1', $history[1]['request']->getHeaderLine('Cookie'));
        $this->assertSame('', $history[2]['request']->getHeaderLine('Cookie'));
        $this->assertSame(1, $transport->getStats()['session_resets']);
        $this->assertSame(1, $transport->getStats()['retries']);
    }

    public function test_transport_errors_are_retried_then_thrown_without_leaking_the_query(): void
    {
        $clock = new FakeClock;
        $error = new ConnectException('cURL error 6 for https://login.ista.com/a?session_code=SECRET', new Request('GET', 'https://login.ista.com/a'));
        $transport = $this->transport(new MockHandler([$error, $error]), $clock, maxRetries: 1, retryDelay: 100);

        try {
            $transport->send($this->get());
            $this->fail('Expected a TransportException');
        } catch (TransportException $e) {
            $this->assertStringNotContainsString('SECRET', $e->getMessage());
            $this->assertStringContainsString('https://login.ista.com/a', $e->getMessage());
            $this->assertInstanceOf(ConnectException::class, $e->getPrevious());
        }

        $this->assertSame(1, $transport->getStats()['retries']);
        $this->assertSame(1, $transport->getStats()['failures']);
        $this->assertCount(1, $clock->getSleepCalls());
    }

    public function test_retry_can_be_disabled_per_request(): void
    {
        $history = [];
        $transport = $this->transport(new MockHandler([new Response(500)]), new FakeClock, $history, maxRetries: 5);

        $this->expectException(HttpException::class);

        try {
            $transport->send(TransportRequest::submitForm('https://login.ista.com/x', 'credential submission', ['a' => 'b'], 'https://login.ista.com/', retry: false));
        } finally {
            $this->assertCount(1, $history);
            $this->assertSame(0, $transport->getStats()['retries']);
        }
    }

    public function test_status_codes_map_to_typed_exceptions(): void
    {
        $cases = [404 => NotFoundException::class, 410 => GoneException::class, 429 => RateLimitException::class, 418 => HttpException::class];

        foreach ($cases as $status => $class) {
            $transport = $this->transport(new MockHandler([new Response($status)]), new FakeClock);

            try {
                $transport->send($this->get());
                $this->fail('Expected '.$class);
            } catch (HttpException $e) {
                $this->assertInstanceOf($class, $e);
                $this->assertSame($status, $e->statusCode);
            }

            $this->assertSame(1, $transport->getStats()['content_failures']);
        }
    }

    public function test_redirects_are_followed_with_get_for_302_and_replayed_for_307(): void
    {
        $history = [];
        $transport = $this->transport(new MockHandler([
            new Response(302, ['Location' => '/next']),
            new Response(307, ['Location' => 'https://login.ista.com/final']),
            new Response(200, [], 'done'),
        ]), new FakeClock, $history);

        $response = $transport->send(TransportRequest::submitForm('https://mijn.ista.nl/post', 'step', ['k' => 'v'], 'https://mijn.ista.nl/'));

        $this->assertSame('done', $response->body);
        $this->assertSame('https://login.ista.com/final', $response->url);
        $this->assertSame('GET', $history[1]['request']->getMethod());
        $this->assertSame('https://mijn.ista.nl/next', (string) $history[1]['request']->getUri());
        $this->assertSame('', (string) $history[1]['request']->getBody());
        $this->assertSame('GET', $history[2]['request']->getMethod());
        $this->assertSame(3, $transport->getStats()['requests']);
        $this->assertSame(1, $transport->getStats()['successes']);
    }

    public function test_307_replays_method_and_body(): void
    {
        $history = [];
        $transport = $this->transport(new MockHandler([new Response(307, ['Location' => '/again']), new Response(200)]), new FakeClock, $history);

        $transport->send(TransportRequest::submitForm('https://mijn.ista.nl/post', 'step', ['k' => 'v'], 'https://mijn.ista.nl/'));

        $this->assertSame('POST', $history[1]['request']->getMethod());
        $this->assertSame('k=v', (string) $history[1]['request']->getBody());
    }

    public function test_redirect_limit_and_missing_location_are_errors(): void
    {
        $responses = array_fill(0, 6, new Response(302, ['Location' => '/loop']));
        $transport = $this->transport(new MockHandler($responses), new FakeClock);

        try {
            $transport->send($this->get());
            $this->fail('Expected an HttpException');
        } catch (HttpException $e) {
            $this->assertStringContainsString('redirect limit', $e->getMessage());
        }

        $transport = $this->transport(new MockHandler([new Response(302)]), new FakeClock);

        $this->expectExceptionMessage('without a Location header');
        $transport->send($this->get());
    }

    public function test_cookies_are_per_host_and_replayed(): void
    {
        $history = [];
        $transport = $this->transport(new MockHandler([
            new Response(200, ['Set-Cookie' => ['mijn=1; Path=/']]),
            new Response(200, ['Set-Cookie' => ['login=2; Path=/']]),
            new Response(200),
            new Response(200),
        ]), new FakeClock, $history);

        $transport->send($this->get('https://mijn.ista.nl/a'));
        $transport->send($this->get('https://login.ista.com/b'));
        $transport->send($this->get('https://mijn.ista.nl/c'));
        $transport->send($this->get('https://login.ista.com/d'));

        $this->assertSame('mijn=1', $history[2]['request']->getHeaderLine('Cookie'));
        $this->assertSame('login=2', $history[3]['request']->getHeaderLine('Cookie'));
    }

    public function test_reset_session_clears_cookies_and_counts(): void
    {
        $history = [];
        $transport = $this->transport(new MockHandler([new Response(200, ['Set-Cookie' => 'a=1']), new Response(200)]), new FakeClock, $history);

        $transport->send($this->get());
        $transport->resetSession();
        $transport->send($this->get());

        $this->assertSame('', $history[1]['request']->getHeaderLine('Cookie'));
        $this->assertSame(1, $transport->getStats()['session_resets']);
    }

    public function test_request_delay_applies_between_operations_but_not_before_the_first(): void
    {
        $clock = new FakeClock;
        $transport = $this->transport(new MockHandler([new Response(200), new Response(200), new Response(200)]), $clock, requestDelay: 250, jitter: 50);

        $transport->send($this->get());
        $this->assertSame([], $clock->getSleepCalls());

        $transport->send($this->get());
        $transport->send($this->get());

        $this->assertCount(2, $clock->getSleepCalls());

        foreach ($clock->getSleepCalls() as $sleep) {
            $this->assertGreaterThanOrEqual(250, $sleep);
            $this->assertLessThanOrEqual(300, $sleep);
        }

        $this->assertGreaterThanOrEqual(500.0, $transport->getStats()['total_sleep_ms']);
    }

    public function test_request_window_limit_throws_until_stats_are_reset(): void
    {
        $transport = $this->transport(new MockHandler([new Response(200), new Response(200), new Response(200)]), new FakeClock, window: 2);

        $transport->send($this->get());
        $transport->send($this->get());

        try {
            $transport->send($this->get());
            $this->fail('Expected a RequestLimitException');
        } catch (RequestLimitException $e) {
            $this->assertStringContainsString('call resetStats()', $e->getMessage());
        }

        $this->assertSame(1, $transport->getStats()['failures']);

        $transport->resetStats();
        $this->assertSame(200, $transport->send($this->get())->statusCode);
    }

    public function test_default_headers_override_browser_headers_case_insensitively_and_proxy_is_passed(): void
    {
        $history = [];
        $transport = $this->transport(new MockHandler([new Response(200)]), new FakeClock, $history, defaultHeaders: ['user-agent' => 'custom-agent/1.0'], proxy: 'http://proxy.example.invalid:8080');

        $transport->send($this->get());

        $this->assertSame(['custom-agent/1.0'], $history[0]['request']->getHeader('User-Agent'));
        $this->assertSame('http://proxy.example.invalid:8080', $history[0]['options']['proxy']);
        $this->assertSame(10.0, (float) $history[0]['options']['timeout']);
    }

    public function test_export_and_import_cookies_round_trip(): void
    {
        $history = [];
        $source = $this->transport(new MockHandler([new Response(200, ['Set-Cookie' => 'a=1; Path=/'])]), new FakeClock);
        $source->send($this->get());

        $target = $this->transport(new MockHandler([new Response(200)]), new FakeClock, $history);
        $target->importCookies($source->exportCookies());
        $target->send($this->get());

        $this->assertSame('a=1', $history[0]['request']->getHeaderLine('Cookie'));
    }

    public function test_sleep_milliseconds_counts_total_sleep_and_ignores_non_positive_values(): void
    {
        $clock = new FakeClock;
        $transport = $this->transport(new MockHandler, $clock);

        $transport->sleepMilliseconds(0);
        $transport->sleepMilliseconds(-5);
        $transport->sleepMilliseconds(120);
        $transport->recordRetry();

        $this->assertSame([120], $clock->getSleepCalls());
        $this->assertSame(120.0, $transport->getStats()['total_sleep_ms']);
        $this->assertSame(1, $transport->getStats()['retries']);
    }
}
