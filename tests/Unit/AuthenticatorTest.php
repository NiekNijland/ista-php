<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use NiekNijland\Ista\Exception\AuthenticationException;
use NiekNijland\Ista\Exception\TransportException;
use NiekNijland\Ista\Support\AuthenticationStep;
use NiekNijland\Ista\Support\Authenticator;
use NiekNijland\Ista\Support\CacheStore;
use NiekNijland\Ista\Support\HttpTransport;
use NiekNijland\Ista\Support\Session;
use NiekNijland\Ista\Tests\ArrayCache;
use NiekNijland\Ista\Tests\LoginResponses;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Throwable;

class AuthenticatorTest extends TestCase
{
    private const string USERNAME = 'user-under-test@example.invalid';

    private const string PASSWORD = 'password-under-test';

    /**
     * @param  array<int, array<string, mixed>>  $history
     */
    private function createAuthenticator(MockHandler $mock, ?ArrayCache $cache = null, array &$history = []): Authenticator
    {
        $handlerStack = HandlerStack::create($mock);
        $handlerStack->push(Middleware::history($history));
        $transport = new HttpTransport(new Client(['handler' => $handlerStack]));

        return new Authenticator($transport, new CacheStore($cache, 3600), self::USERNAME, self::PASSWORD);
    }

    public function test_successful_login_extracts_jwt(): void
    {
        $authenticator = $this->createAuthenticator(new MockHandler(LoginResponses::successful()));

        $session = $authenticator->authenticate();

        $this->assertSame('CSRF-TOKEN-PLACEHOLDER', $session->csrfToken);
        $this->assertSame('USER-KEY-PLACEHOLDER', $session->userKey);
    }

    public function test_login_starts_at_home_login_and_follows_the_redirect_chain(): void
    {
        $history = [];
        $authenticator = $this->createAuthenticator(new MockHandler(LoginResponses::successful()), history: $history);

        $authenticator->authenticate();

        $this->assertCount(4, $history);
        $this->assertSame('GET', $history[0]['request']->getMethod());
        $this->assertSame('https://mijn.ista.nl/home/login', (string) $history[0]['request']->getUri());
        $this->assertSame('GET', $history[1]['request']->getMethod());
        $this->assertSame(LoginResponses::AUTH_URL, (string) $history[1]['request']->getUri());
        $this->assertSame('POST', $history[2]['request']->getMethod());
        $this->assertSame('POST', $history[3]['request']->getMethod());
        $this->assertSame('https://mijn.ista.nl/signin-oidc', (string) $history[3]['request']->getUri());
    }

    public function test_every_request_of_the_flow_carries_navigation_headers(): void
    {
        $history = [];
        $authenticator = $this->createAuthenticator(new MockHandler(LoginResponses::successful()), history: $history);

        $authenticator->authenticate();

        foreach ($history as $entry) {
            $request = $entry['request'];

            $this->assertSame('navigate', $request->getHeaderLine('Sec-Fetch-Mode'));
            $this->assertSame('document', $request->getHeaderLine('Sec-Fetch-Dest'));
            $this->assertSame('?1', $request->getHeaderLine('Sec-Fetch-User'));
            $this->assertSame('1', $request->getHeaderLine('Upgrade-Insecure-Requests'));
            $this->assertStringContainsString('text/html', $request->getHeaderLine('Accept'));
            $this->assertStringContainsString('nl-NL', $request->getHeaderLine('Accept-Language'));
            $this->assertStringContainsString('Mozilla/5.0', $request->getHeaderLine('User-Agent'));
        }

        $this->assertSame('none', $history[0]['request']->getHeaderLine('Sec-Fetch-Site'));
        $this->assertSame('same-origin', $history[2]['request']->getHeaderLine('Sec-Fetch-Site'));
        $this->assertSame('cross-site', $history[3]['request']->getHeaderLine('Sec-Fetch-Site'));
        $this->assertSame('https://login.ista.com', $history[3]['request']->getHeaderLine('Origin'));
    }

    public function test_server_that_rejects_requests_without_navigation_headers_still_logs_in(): void
    {
        $responses = LoginResponses::successful();
        $guard = static fn (Response $response): callable => static fn (RequestInterface $request): Response => $request->getHeaderLine('Sec-Fetch-Mode') === 'navigate'
            ? $response
            : new Response(401);

        $mock = new MockHandler(array_map($guard, $responses));

        $this->assertSame('CSRF-TOKEN-PLACEHOLDER', $this->createAuthenticator($mock)->authenticate()->csrfToken);
    }

    public function test_entry_point_401_names_the_step_and_status(): void
    {
        $authenticator = $this->createAuthenticator(new MockHandler([new Response(401)]));

        try {
            $authenticator->authenticate();
            $this->fail('Expected an AuthenticationException');
        } catch (AuthenticationException $e) {
            $this->assertSame(AuthenticationStep::LoginPage, $e->step);
            $this->assertSame(401, $e->statusCode);
            $this->assertStringContainsString('step "login page"', $e->getMessage());
            $this->assertStringContainsString('HTTP 401', $e->getMessage());
        }
    }

    public function test_credentials_are_posted_to_the_decoded_form_action_with_hidden_fields(): void
    {
        $history = [];
        $authenticator = $this->createAuthenticator(new MockHandler(LoginResponses::successful()), history: $history);

        $authenticator->authenticate();

        $request = $history[2]['request'];
        parse_str((string) $request->getBody(), $form);

        $this->assertSame(
            'https://login.ista.com/realms/portal_nl/login-actions/authenticate?session_code=SESSION-CODE-PLACEHOLDER&execution=EXECUTION-PLACEHOLDER&client_id=mijnista&tab_id=TAB-ID-PLACEHOLDER&client_data=CLIENT-DATA-PLACEHOLDER',
            (string) $request->getUri(),
        );
        $this->assertSame(self::USERNAME, $form['username']);
        $this->assertSame(self::PASSWORD, $form['password']);
        $this->assertArrayHasKey('credentialId', $form);
        $this->assertArrayNotHasKey('demoCheckbox', $form);
    }

    public function test_oidc_callback_posts_the_form_post_fields(): void
    {
        $history = [];
        $authenticator = $this->createAuthenticator(new MockHandler(LoginResponses::successful()), history: $history);

        $authenticator->authenticate();

        parse_str((string) $history[3]['request']->getBody(), $form);

        $this->assertSame(['code', 'iss', 'state', 'session_state'], array_keys($form));
        $this->assertSame('https://login.ista.com/realms/portal_nl', $form['iss']);
    }

    public function test_callback_fields_are_extracted_regardless_of_attribute_order_and_quoting(): void
    {
        $history = [];
        $mock = new MockHandler([
            LoginResponses::entryRedirect(),
            LoginResponses::loginPage(),
            new Response(200, [], LoginResponses::fixture('oidc-callback-reordered.html')),
            LoginResponses::homePage(),
        ]);
        $authenticator = $this->createAuthenticator($mock, history: $history);

        $authenticator->authenticate();

        parse_str((string) $history[3]['request']->getBody(), $form);

        $this->assertSame(['code' => 'AUTH-CODE-PLACEHOLDER', 'state' => 'STATE & PLACEHOLDER'], $form);
    }

    public function test_cookies_stay_on_their_own_host(): void
    {
        $history = [];
        $authenticator = $this->createAuthenticator(new MockHandler(LoginResponses::successful()), history: $history);

        $authenticator->authenticate();

        $this->assertSame('', $history[0]['request']->getHeaderLine('Cookie'));
        $this->assertSame('', $history[1]['request']->getHeaderLine('Cookie'));
        $this->assertSame('AUTH_SESSION_ID=PLACEHOLDER; KC_RESTART=PLACEHOLDER', $history[2]['request']->getHeaderLine('Cookie'));
        $this->assertStringContainsString('.AspNetCore.Correlation.PLACEHOLDER=PLACEHOLDER', $history[3]['request']->getHeaderLine('Cookie'));
        $this->assertStringNotContainsString('AUTH_SESSION_ID', $history[3]['request']->getHeaderLine('Cookie'));
    }

    public function test_redirect_after_the_callback_post_is_followed_as_get(): void
    {
        $history = [];
        $mock = new MockHandler([
            LoginResponses::entryRedirect(),
            LoginResponses::loginPage(),
            LoginResponses::callbackPage(),
            new Response(302, ['Location' => '/home/index', 'Set-Cookie' => ['.AspNetCore.Cookies=PLACEHOLDER; path=/; secure']]),
            LoginResponses::homePage(),
        ]);
        $authenticator = $this->createAuthenticator($mock, history: $history);

        $session = $authenticator->authenticate();

        $this->assertSame('CSRF-TOKEN-PLACEHOLDER', $session->csrfToken);
        $this->assertCount(5, $history);
        $this->assertSame('GET', $history[4]['request']->getMethod());
        $this->assertSame('https://mijn.ista.nl/home/index', (string) $history[4]['request']->getUri());
        $this->assertSame('', (string) $history[4]['request']->getBody());
        $this->assertStringContainsString('.AspNetCore.Cookies=PLACEHOLDER', $history[4]['request']->getHeaderLine('Cookie'));
    }

    public function test_missing_login_form_throws_authentication_exception(): void
    {
        $mock = new MockHandler([
            new Response(200, [], '<html><body><h1>No form here</h1></body></html>'),
        ]);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('login form not found');

        $this->createAuthenticator($mock)->authenticate();
    }

    public function test_rejected_credentials_are_reported_without_echoing_them(): void
    {
        $mock = new MockHandler([
            LoginResponses::entryRedirect(),
            LoginResponses::loginPage(),
            LoginResponses::loginPage(),
        ]);

        try {
            $this->createAuthenticator($mock)->authenticate();
            $this->fail('Expected an AuthenticationException');
        } catch (AuthenticationException $e) {
            $this->assertSame(AuthenticationStep::Credentials, $e->step);
            $this->assertStringContainsString('login form was returned again', $e->getMessage());
            $this->assertStringNotContainsString(self::USERNAME, $e->getMessage());
            $this->assertStringNotContainsString(self::PASSWORD, $e->getMessage());
        }
    }

    public function test_credential_post_is_never_replayed(): void
    {
        $history = [];
        $mock = new MockHandler([
            LoginResponses::entryRedirect(),
            LoginResponses::loginPage(),
            new Response(500),
        ]);
        $handlerStack = HandlerStack::create($mock);
        $handlerStack->push(Middleware::history($history));
        $transport = new HttpTransport(new Client(['handler' => $handlerStack]), maxRetries: 3, retryDelayMilliseconds: 0);
        $authenticator = new Authenticator($transport, new CacheStore(null, 3600), self::USERNAME, self::PASSWORD);

        try {
            $authenticator->authenticate();
            $this->fail('Expected an AuthenticationException');
        } catch (AuthenticationException $e) {
            $this->assertSame(AuthenticationStep::Credentials, $e->step);
            $this->assertSame(500, $e->statusCode);
            $this->assertStringContainsString('step "credential submission" (HTTP 500)', $e->getMessage());
        }

        $this->assertCount(3, $history);
    }

    public function test_form_posting_to_an_untrusted_host_is_refused(): void
    {
        $evilLoginPage = str_replace('https://login.ista.com/', 'https://evil.example.invalid/', LoginResponses::fixture('keycloak-login-form.html'));
        $history = [];
        $mock = new MockHandler([
            LoginResponses::entryRedirect(),
            new Response(200, [], $evilLoginPage),
        ]);

        try {
            $this->createAuthenticator($mock, history: $history)->authenticate();
            $this->fail('Expected an AuthenticationException');
        } catch (AuthenticationException $e) {
            $this->assertStringContainsString('untrusted address', $e->getMessage());
            $this->assertCount(2, $history);
        }
    }

    public function test_missing_oidc_callback_form_throws_authentication_exception(): void
    {
        $mock = new MockHandler([
            LoginResponses::entryRedirect(),
            LoginResponses::loginPage(),
            new Response(200, [], '<html><body>No OIDC fields</body></html>'),
        ]);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('OIDC callback form not found');

        $this->createAuthenticator($mock)->authenticate();
    }

    public function test_missing_csrf_token_throws_authentication_exception(): void
    {
        $mock = new MockHandler([
            LoginResponses::entryRedirect(),
            LoginResponses::loginPage(),
            LoginResponses::callbackPage(),
            new Response(200, [], '<html><body><h1>No session here</h1></body></html>'),
        ]);

        try {
            $this->createAuthenticator($mock)->authenticate();
            $this->fail('Expected an AuthenticationException');
        } catch (AuthenticationException $e) {
            $this->assertSame(AuthenticationStep::Session, $e->step);
            $this->assertStringContainsString('CSRF token not found', $e->getMessage());
        }
    }

    public function test_missing_session_marker_throws_authentication_exception(): void
    {
        $mock = new MockHandler([
            LoginResponses::entryRedirect(),
            LoginResponses::loginPage(),
            LoginResponses::callbackPage(),
            new Response(200, [], '<html><head><meta name="csrf-token" content="X"></head><body><input id="__twj_" value=""></body></html>'),
        ]);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('session marker missing');

        $this->createAuthenticator($mock)->authenticate();
    }

    public function test_csrf_token_is_found_regardless_of_attribute_order(): void
    {
        $mock = new MockHandler([
            LoginResponses::entryRedirect(),
            LoginResponses::loginPage(),
            LoginResponses::callbackPage(),
            new Response(200, [], '<html><head><META CONTENT="reordered-csrf" NAME="csrf-token"></head><body><input value="1" type="hidden" ID="__twj_"></body></html>'),
        ]);

        $this->assertSame('reordered-csrf', $this->createAuthenticator($mock)->authenticate()->csrfToken);
    }

    public function test_network_error_names_the_step_and_does_not_leak_the_query_string(): void
    {
        $mock = new MockHandler([
            new ConnectException(
                'cURL error 6: Could not resolve host for https://mijn.ista.nl/home/login?session_code=SECRET-SESSION',
                new Request('GET', 'https://mijn.ista.nl/home/login'),
            ),
        ]);

        try {
            $this->createAuthenticator($mock)->authenticate();
            $this->fail('Expected a TransportException');
        } catch (TransportException $e) {
            $this->assertSame('login page', $e->step);
            $this->assertStringContainsString('Ista login page request failed', $e->getMessage());
            $this->assertStringNotContainsString('SECRET-SESSION', $e->getMessage());
        }
    }

    public function test_network_error_on_credential_post_does_not_chain_the_request(): void
    {
        $mock = new MockHandler([
            LoginResponses::entryRedirect(),
            LoginResponses::loginPage(),
            new ConnectException('Connection refused', new Request('POST', 'https://login.ista.com/x', [], 'password='.self::PASSWORD)),
        ]);

        try {
            $this->createAuthenticator($mock)->authenticate();
            $this->fail('Expected a TransportException');
        } catch (TransportException $e) {
            $this->assertSame('credential submission', $e->step);
            $this->assertNotInstanceOf(Throwable::class, $e->getPrevious());
        }
    }

    public function test_cached_session_avoids_reauthentication_and_restores_cookies(): void
    {
        $cache = new ArrayCache;

        $first = $this->createAuthenticator(new MockHandler(LoginResponses::successful()), $cache)->authenticate();

        $history = [];
        $second = $this->createAuthenticator(new MockHandler, $cache, $history)->authenticate();

        $this->assertInstanceOf(Session::class, $second);
        $this->assertSame($first->csrfToken, $second->csrfToken);
        $this->assertSame([], $history);
    }

    public function test_corrupt_cached_session_is_ignored(): void
    {
        $cache = new ArrayCache;
        $cache->set('ista:session', ['csrf' => 'x', 'cookies' => ['mijn.ista.nl' => ['a' => 'not-an-array']]]);

        $session = $this->createAuthenticator(new MockHandler(LoginResponses::successful()), $cache)->authenticate();

        $this->assertSame('CSRF-TOKEN-PLACEHOLDER', $session->csrfToken);
    }

    public function test_login_ignores_the_cache_and_overwrites_it(): void
    {
        $cache = new ArrayCache;
        $cache->set('ista:session', ['csrf' => 'stale', 'cookies' => ['mijn.ista.nl' => ['a' => ['value' => 'b', 'path' => '/']]]]);

        $session = $this->createAuthenticator(new MockHandler(LoginResponses::successful()), $cache)->login();

        $this->assertSame('CSRF-TOKEN-PLACEHOLDER', $session->csrfToken);
        $stored = $cache->get('ista:session');
        $this->assertIsArray($stored);
        $this->assertSame('CSRF-TOKEN-PLACEHOLDER', $stored['csrf']);
    }

    public function test_forget_cached_session_removes_the_cache_entry(): void
    {
        $cache = new ArrayCache;
        $cache->set('ista:session', ['csrf' => 'stale']);

        $this->createAuthenticator(new MockHandler, $cache)->forgetCachedSession();

        $this->assertNull($cache->get('ista:session'));
    }
}
