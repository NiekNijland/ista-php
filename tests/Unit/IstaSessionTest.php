<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Tests\Unit;

use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use NiekNijland\Ista\Exception\AuthenticationException;
use NiekNijland\Ista\Exception\ConfigurationException;
use NiekNijland\Ista\Exception\HttpException;
use NiekNijland\Ista\Exception\NotReadyException;
use NiekNijland\Ista\Exception\RateLimitException;
use NiekNijland\Ista\Exception\RequestLimitException;
use NiekNijland\Ista\Ista;
use NiekNijland\Ista\Support\BrowserHeaders;
use NiekNijland\Ista\Testing\FakeClock;
use NiekNijland\Ista\Tests\ArrayCache;
use NiekNijland\Ista\Tests\LoginResponses;
use PHPUnit\Framework\TestCase;

class IstaSessionTest extends TestCase
{
    private const string PASSWORD = 'password-under-test';

    private function fixture(string $name): string
    {
        return LoginResponses::fixture($name);
    }

    /**
     * @param  array<int, array<string, mixed>>  $history
     */
    private function createClient(MockHandler $mock, ?FakeClock $clock = null, ?ArrayCache $cache = null, array &$history = [], int $maxRetries = 0, int $monthlyMaxAttempts = 10, int $maxRequestsPerWindow = 0): Ista
    {
        $handlerStack = HandlerStack::create($mock);
        $handlerStack->push(Middleware::history($history));

        return new Ista(
            username: 'jan@example.invalid',
            password: self::PASSWORD,
            httpClient: new Client(['handler' => $handlerStack]),
            cache: $cache,
            maxRetries: $maxRetries,
            retryDelayMilliseconds: 0,
            clock: $clock ?? new FakeClock,
            maxRequestsPerWindow: $maxRequestsPerWindow,
            monthlyMaxAttempts: $monthlyMaxAttempts,
        );
    }

    private function userValues(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], $this->fixture('user-values.json'));
    }

    private function monthValues(?int $hasMonths = null): Response
    {
        $data = json_decode($this->fixture('month-values.json'), true);
        $this->assertIsArray($data);

        if ($hasMonths !== null) {
            $data['hs'] = $hasMonths;
        }

        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($data));
    }

    private function notReady(?string $retryAfter = null): Response
    {
        return new Response(425, $retryAfter === null ? [] : ['Retry-After' => $retryAfter], '{"status":425}');
    }

    public function test_api_calls_carry_the_portal_headers_cookies_and_csrf_token(): void
    {
        $history = [];
        $mock = new MockHandler([...LoginResponses::successful(), $this->userValues()]);

        $this->createClient($mock, history: $history)->getUserValues();

        $request = $history[4]['request'];

        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://mijn.ista.nl/api/Values/UserValues', (string) $request->getUri());
        $this->assertSame(BrowserHeaders::API_AUTHORIZATION, $request->getHeaderLine('Authorization'));
        $this->assertSame('CSRF-TOKEN-PLACEHOLDER', $request->getHeaderLine('X-CSRF-TOKEN-ista-NL_TP'));
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertSame('cors', $request->getHeaderLine('Sec-Fetch-Mode'));
        $this->assertSame('same-origin', $request->getHeaderLine('Sec-Fetch-Site'));
        $this->assertSame('{}', (string) $request->getBody());
        $this->assertStringContainsString('.AspNetCore.Cookies=PLACEHOLDER', $request->getHeaderLine('Cookie'));
        $this->assertStringNotContainsString('AUTH_SESSION_ID', $request->getHeaderLine('Cookie'));
    }

    public function test_expired_session_triggers_exactly_one_relogin_counted_as_retry(): void
    {
        $history = [];
        $mock = new MockHandler([
            ...LoginResponses::successful(),
            new Response(401),
            ...LoginResponses::successful(),
            $this->userValues(),
        ]);

        $ista = $this->createClient($mock, history: $history);
        $result = $ista->getUserValues();

        $this->assertSame('CUST-12345', $result->customers[0]->cuid);
        $this->assertCount(10, $history);

        $stats = $ista->getStats();
        $this->assertSame(10, $stats['requests']);
        $this->assertSame(1, $stats['retries']);
        $this->assertSame(1, $stats['content_failures']);
        $this->assertSame(7, $stats['successes']);
        $this->assertSame(2, $stats['session_resets']);
    }

    public function test_second_401_after_fresh_login_is_an_authentication_failure_not_a_loop(): void
    {
        $history = [];
        $mock = new MockHandler([
            ...LoginResponses::successful(),
            new Response(401),
            ...LoginResponses::successful(),
            new Response(401),
        ]);

        $ista = $this->createClient($mock, history: $history);

        try {
            $ista->getUserValues();
            $this->fail('Expected an AuthenticationException');
        } catch (AuthenticationException $e) {
            $this->assertSame(401, $e->statusCode);
            $this->assertStringContainsString('right after a fresh login', $e->getMessage());
            $this->assertStringNotContainsString(self::PASSWORD, $e->getMessage());
        }

        $this->assertCount(10, $history);
        $this->assertSame(0, $mock->count());
    }

    public function test_non_401_errors_do_not_trigger_a_relogin(): void
    {
        $history = [];
        $mock = new MockHandler([...LoginResponses::successful(), new Response(500)]);

        $ista = $this->createClient($mock, history: $history);

        try {
            $ista->getUserValues();
            $this->fail('Expected an HttpException');
        } catch (HttpException $e) {
            $this->assertSame(500, $e->statusCode);
            $this->assertSame('Ista UserValues request failed with HTTP 500.', $e->getMessage());
        }

        $this->assertCount(5, $history);
        $this->assertSame(0, $ista->getStats()['retries']);
    }

    public function test_cached_session_is_reused_without_login_and_cookies_are_restored(): void
    {
        $cache = new ArrayCache;

        $this->createClient(new MockHandler([...LoginResponses::successful(), $this->userValues()]), cache: $cache)->getUserValues();
        $cache->delete('ista:user-values');

        $history = [];
        $mock = new MockHandler([new Response(200, [], $this->fixture('consumption-averages.json'))]);
        $this->createClient($mock, cache: $cache, history: $history)->getConsumptionAverages('CUST-12345', new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-12-31'));

        $this->assertCount(1, $history);
        $this->assertStringContainsString('.AspNetCore.Cookies=PLACEHOLDER', $history[0]['request']->getHeaderLine('Cookie'));
        $this->assertSame('CSRF-TOKEN-PLACEHOLDER', $history[0]['request']->getHeaderLine('X-CSRF-TOKEN-ista-NL_TP'));
    }

    public function test_cached_session_that_yields_no_customers_triggers_a_relogin(): void
    {
        $cache = new ArrayCache;
        $this->createClient(new MockHandler(LoginResponses::successful()), cache: $cache)->resetStats();
        $this->createClient(new MockHandler([...LoginResponses::successful(), $this->userValues()]), cache: $cache)->getConsumptionAverages('c', new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-12-31'));
        $cache->delete('ista:consumption-averages:c:2026-01-01:2026-12-31');

        $history = [];
        $mock = new MockHandler([
            new Response(200, [], '{"Cus":[]}'),
            ...LoginResponses::successful(),
            $this->userValues(),
        ]);
        $result = $this->createClient($mock, cache: $cache, history: $history)->getUserValues();

        $this->assertCount(1, $result->customers);
        $this->assertCount(6, $history);
    }

    public function test_fresh_login_that_yields_no_customers_is_accepted(): void
    {
        $mock = new MockHandler([...LoginResponses::successful(), new Response(200, [], '{"Cus":[]}')]);

        $this->assertSame([], $this->createClient($mock)->getUserValues()->customers);
    }

    public function test_session_is_refreshed_when_it_is_older_than_ten_minutes(): void
    {
        $clock = new FakeClock(1000.0);
        $history = [];
        $mock = new MockHandler([
            ...LoginResponses::successful(),
            $this->userValues(),
            new Response(200),
            new Response(200, [], $this->fixture('consumption-averages.json')),
        ]);

        $ista = $this->createClient($mock, $clock, history: $history);
        $ista->getUserValues();
        $clock->setNow(1000.0 + 601);
        $ista->getConsumptionAverages('CUST-12345', new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-12-31'));

        $this->assertCount(7, $history);
        $this->assertSame('GET', $history[5]['request']->getMethod());
        $this->assertSame('https://mijn.ista.nl/api/Authorization/RefreshToken', (string) $history[5]['request']->getUri());
        $this->assertSame(BrowserHeaders::API_AUTHORIZATION, $history[5]['request']->getHeaderLine('Authorization'));
        $this->assertSame('', $history[5]['request']->getHeaderLine('X-CSRF-TOKEN-ista-NL_TP'));
    }

    public function test_session_is_not_refreshed_within_ten_minutes(): void
    {
        $clock = new FakeClock(1000.0);
        $history = [];
        $mock = new MockHandler([
            ...LoginResponses::successful(),
            $this->userValues(),
            new Response(200, [], $this->fixture('consumption-averages.json')),
        ]);

        $ista = $this->createClient($mock, $clock, history: $history);
        $ista->getUserValues();
        $clock->setNow(1000.0 + 599);
        $ista->getConsumptionAverages('CUST-12345', new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-12-31'));

        $this->assertCount(6, $history);
    }

    public function test_failed_refresh_does_not_fail_the_call(): void
    {
        $clock = new FakeClock(1000.0);
        $mock = new MockHandler([
            ...LoginResponses::successful(),
            $this->userValues(),
            new Response(500),
            new Response(200, [], $this->fixture('consumption-averages.json')),
        ]);

        $ista = $this->createClient($mock, $clock);
        $ista->getUserValues();
        $clock->setNow(2000.0);

        $result = $ista->getConsumptionAverages('CUST-12345', new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-12-31'));

        $this->assertSame('01-01-2026', $result->curStart);
    }

    public function test_refresh_session_calls_the_refresh_endpoint(): void
    {
        $history = [];
        $mock = new MockHandler([...LoginResponses::successful(), new Response(200)]);

        $this->createClient($mock, history: $history)->refreshSession();

        $this->assertCount(5, $history);
        $this->assertSame('/api/Authorization/RefreshToken', $history[4]['request']->getUri()->getPath());
    }

    public function test_month_values_polls_through_425_with_the_portal_backoff(): void
    {
        $clock = new FakeClock;
        $mock = new MockHandler([...LoginResponses::successful(), $this->notReady(), $this->notReady(), $this->notReady(), $this->monthValues()]);

        $ista = $this->createClient($mock, $clock);
        $result = $ista->getMonthlyConsumption('CUST-12345');

        $this->assertSame('CUST-12345', $result->cuid);
        $this->assertSame([2000, 4000, 8000], $clock->getSleepCalls());
        $this->assertSame(14000.0, $ista->getStats()['total_sleep_ms']);
        $this->assertSame(3, $ista->getStats()['content_failures']);
    }

    public function test_month_values_backoff_is_capped_and_honours_retry_after(): void
    {
        $clock = new FakeClock;
        $mock = new MockHandler([
            ...LoginResponses::successful(),
            $this->notReady('9'),
            $this->notReady(),
            $this->notReady(),
            $this->notReady(),
            $this->notReady('120'),
            $this->monthValues(),
        ]);

        $this->createClient($mock, $clock)->getMonthlyConsumption('CUST-12345');

        $this->assertSame([9000, 4000, 8000, 15000, 15000], $clock->getSleepCalls());
    }

    public function test_month_values_gives_up_with_not_ready_exception_when_nothing_arrives(): void
    {
        $clock = new FakeClock;
        $mock = new MockHandler([...LoginResponses::successful(), $this->notReady('3'), $this->notReady('3'), $this->notReady('3')]);

        $ista = $this->createClient($mock, $clock, monthlyMaxAttempts: 3);

        try {
            $ista->getMonthlyConsumption('CUST-12345');
            $this->fail('Expected a NotReadyException');
        } catch (NotReadyException $e) {
            $this->assertSame(425, $e->statusCode);
            $this->assertSame(3, $e->retryAfterSeconds);
        }

        $this->assertSame([3000, 4000], $clock->getSleepCalls());
    }

    public function test_month_values_returns_partial_data_when_attempts_run_out_and_does_not_cache_it(): void
    {
        $cache = new ArrayCache;
        $mock = new MockHandler([...LoginResponses::successful(), $this->monthValues(1), $this->monthValues(1)]);

        $result = $this->createClient($mock, cache: $cache, monthlyMaxAttempts: 2)->getMonthlyConsumption('CUST-12345');

        $this->assertSame(1, $result->hasMonths);
        $this->assertLessThan($result->showMonths, $result->hasMonths);
        $this->assertNull($cache->get('ista:monthly-consumption:CUST-12345'));
    }

    public function test_month_values_polls_until_complete_and_caches_the_complete_result(): void
    {
        $cache = new ArrayCache;
        $clock = new FakeClock;
        $mock = new MockHandler([...LoginResponses::successful(), $this->monthValues(1), $this->monthValues()]);

        $result = $this->createClient($mock, $clock, $cache)->getMonthlyConsumption('CUST-12345');

        $this->assertGreaterThanOrEqual($result->showMonths, $result->hasMonths);
        $this->assertSame([2000], $clock->getSleepCalls());
        $this->assertNotNull($cache->get('ista:monthly-consumption:CUST-12345'));
    }

    public function test_consumption_averages_use_the_portal_payload(): void
    {
        $history = [];
        $mock = new MockHandler([...LoginResponses::successful(), new Response(200, [], $this->fixture('consumption-averages.json'))]);

        $result = $this->createClient($mock, history: $history)->getConsumptionAverages('CUST-12345', new DateTimeImmutable('2025-01-01'), new DateTimeImmutable('2025-12-31'), 'en');

        $this->assertSame(['LANG' => 'en', 'Cuid' => 'CUST-12345', 'PAR' => ['start' => '2025-01-01', 'end' => '2025-12-31', 'cuid' => 'CUST-12345']], json_decode((string) $history[4]['request']->getBody(), true));
        $this->assertSame(915.0, $result->getNormalizedValueForService(1));
        $this->assertNull($result->getNormalizedValueForService(99));
    }

    public function test_get_profile_reads_the_profile_fragment(): void
    {
        $history = [];
        $mock = new MockHandler([...LoginResponses::successful(), new Response(200, [], $this->fixture('profile.html'))]);

        $profile = $this->createClient($mock, history: $history)->getProfile();

        $this->assertSame('GET', $history[4]['request']->getMethod());
        $this->assertSame('https://mijn.ista.nl/profile', (string) $history[4]['request']->getUri());
        $this->assertSame('https://mijn.ista.nl/Home', $history[4]['request']->getHeaderLine('Referer'));
        $this->assertSame('Jan', $profile->givenName);
        $this->assertSame('Jansen', $profile->familyName);
        $this->assertSame('jan.jansen', $profile->username);
        $this->assertSame('jan.jansen@example.invalid', $profile->email);
        $this->assertSame('0612345678', $profile->phone);
        $this->assertSame('01-01-2026 12:00', $profile->previousVisit);
        $this->assertTrue($profile->multiFactorEnabled);
    }

    public function test_get_settings_reads_the_selected_culture_and_options(): void
    {
        $mock = new MockHandler([...LoginResponses::successful(), new Response(200, [], $this->fixture('settings.html'))]);

        $settings = $this->createClient($mock)->getSettings();

        $this->assertSame('nl-NL', $settings->culture);
        $this->assertCount(3, $settings->availableCultures);
        $this->assertSame('fr-FR', $settings->availableCultures[2]->code);
        $this->assertSame('français (France) (fr-FR)', $settings->availableCultures[2]->name);
    }

    public function test_page_that_lands_on_the_login_host_triggers_one_relogin(): void
    {
        $history = [];
        $mock = new MockHandler([
            ...LoginResponses::successful(),
            new Response(302, ['Location' => LoginResponses::AUTH_URL]),
            LoginResponses::loginPage(),
            ...LoginResponses::successful(),
            new Response(200, [], $this->fixture('profile.html')),
        ]);

        $profile = $this->createClient($mock, history: $history)->getProfile();

        $this->assertSame('Jan', $profile->givenName);
        $this->assertCount(11, $history);
    }

    public function test_reset_session_forgets_cookies_and_cached_session_and_counts(): void
    {
        $cache = new ArrayCache;
        $mock = new MockHandler([...LoginResponses::successful(), $this->userValues()]);
        $ista = $this->createClient($mock, cache: $cache);
        $ista->getUserValues();
        $before = $ista->getStats()['session_resets'];

        $ista->resetSession();

        $this->assertSame($before + 1, $ista->getStats()['session_resets']);
        $this->assertNull($cache->get('ista:session'));
    }

    public function test_reset_stats_zeroes_everything(): void
    {
        $ista = $this->createClient(new MockHandler([...LoginResponses::successful(), $this->userValues()]));
        $ista->getUserValues();

        $ista->resetStats();

        $this->assertSame([
            'requests' => 0,
            'successes' => 0,
            'failures' => 0,
            'content_failures' => 0,
            'retries' => 0,
            'session_resets' => 0,
            'last_request_at' => null,
            'total_sleep_ms' => 0.0,
        ], $ista->getStats());
    }

    public function test_transport_errors_are_retried_during_api_calls(): void
    {
        $clock = new FakeClock;
        $mock = new MockHandler([
            ...LoginResponses::successful(),
            new ConnectException('boom', new Request('POST', 'https://mijn.ista.nl/api/Values/UserValues')),
            new Response(503, ['Retry-After' => '2']),
            $this->userValues(),
        ]);

        $ista = $this->createClient($mock, $clock, maxRetries: 3);
        $ista->getUserValues();

        $this->assertSame(2, $ista->getStats()['retries']);
        $this->assertSame([2000], $clock->getSleepCalls());
    }

    public function test_rate_limit_after_exhausted_retries_exposes_retry_after(): void
    {
        $mock = new MockHandler([...LoginResponses::successful(), new Response(429, ['Retry-After' => '30'])]);

        try {
            $this->createClient($mock)->getUserValues();
            $this->fail('Expected a RateLimitException');
        } catch (RateLimitException $e) {
            $this->assertSame(30, $e->retryAfterSeconds);
        }
    }

    public function test_request_window_limit_stops_further_requests(): void
    {
        $mock = new MockHandler([...LoginResponses::successful()]);
        $ista = $this->createClient($mock, maxRequestsPerWindow: 3);

        $this->expectException(RequestLimitException::class);
        $this->expectExceptionMessage('request window limit exceeded');

        try {
            $ista->getUserValues();
        } finally {
            $this->assertSame(1, $ista->getStats()['failures']);
        }
    }

    public function test_invalid_options_are_rejected(): void
    {
        foreach ([
            ['requestTimeoutSeconds' => 0.0],
            ['maxRetries' => -1],
            ['retryDelayMilliseconds' => -1],
            ['requestDelayMilliseconds' => -1],
            ['requestDelayJitterMilliseconds' => -1],
            ['maxRequestsPerWindow' => -1],
            ['monthlyMaxAttempts' => 0],
            ['proxyUrl' => 'not a url'],
        ] as $options) {
            try {
                new Ista('a', 'b', ...$options);
                $this->fail('Expected a ConfigurationException for '.array_key_first($options));
            } catch (ConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
