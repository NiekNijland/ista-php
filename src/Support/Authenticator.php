<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Support;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use NiekNijland\Ista\Exception\AuthenticationException;
use NiekNijland\Ista\Exception\HttpException;
use SensitiveParameter;

/**
 * Logs in through the OpenID Connect flow of mijn.ista.nl:
 *
 * 1. GET /home/login (browser navigation headers required) redirects to the Keycloak login page on login.ista.com.
 * 2. POST the username and password to the form action of that page.
 * 3. Keycloak answers with a form_post page; POST its hidden fields to /signin-oidc, which sets the session cookies
 *    and redirects to /Home.
 * 4. The /Home page carries the CSRF token in <meta name="csrf-token"> (and a "__twj_" marker plus the "__ukey_" user key).
 *    There is no JWT any more: the session is the set of cookies held by the transport plus that CSRF token.
 *
 * Every request goes through the shared HttpTransport, so headers, redirects and cookies are handled in one place.
 * Exceptions state the failing step and HTTP status, never credentials, cookies, tokens or response bodies.
 */
class Authenticator
{
    private const string ENTRY_URL = 'https://mijn.ista.nl/home/login';

    private const string SESSION_CACHE_KEY = 'ista:session';

    private const string SESSION_MARKER_ID = '__twj_';

    private const string USER_KEY_ID = '__ukey_';

    private const string KEYCLOAK_FORM_ID = 'kc-form-login';

    /** @var list<string> */
    private const array TRUSTED_HOSTS = ['mijn.ista.nl', 'login.ista.com'];

    public function __construct(
        private readonly HttpTransport $transport,
        private readonly CacheStore $cacheStore,
        private readonly string $username,
        #[SensitiveParameter]
        private readonly string $password,
    ) {}

    /**
     * Restores the cached session (cookies and CSRF token) when there is one, otherwise logs in.
     *
     * @throws AuthenticationException
     */
    public function authenticate(): Session
    {
        return $this->restoreCachedSession() ?? $this->login();
    }

    /**
     * Runs the full login flow, ignoring any cached session.
     *
     * @throws AuthenticationException
     */
    public function login(): Session
    {
        $this->transport->resetSession();

        $loginPage = $this->request(TransportRequest::navigate(self::ENTRY_URL, 'login page'), AuthenticationStep::LoginPage);
        $callbackPage = $this->submitCredentials($loginPage);
        $homePage = $this->isAuthenticatedPage($callbackPage->body) ? $callbackPage : $this->submitOidcCallback($callbackPage);

        $session = $this->extractSession($homePage->body);

        $this->rememberSession($session);

        return $session;
    }

    public function forgetCachedSession(): void
    {
        $this->cacheStore->forget(self::SESSION_CACHE_KEY);
    }

    /**
     * Persists the session together with the cookies currently held by the transport.
     */
    public function rememberSession(Session $session): void
    {
        $this->cacheStore->store(self::SESSION_CACHE_KEY, [
            'csrf' => $session->csrfToken,
            'user_key' => $session->userKey,
            'created_at' => $session->createdAt,
            'cookies' => $this->transport->exportCookies(),
        ]);
    }

    public function restoreCachedSession(): ?Session
    {
        $data = $this->cacheStore->fetch(
            self::SESSION_CACHE_KEY,
            static fn (array $data): CachedSession => new CachedSession($data),
        );

        if (! $data instanceof CachedSession) {
            return null;
        }

        $data = $data->data;
        $cookies = $data['cookies'] ?? null;
        $csrf = $data['csrf'] ?? null;

        if (! is_string($csrf) || $csrf === '' || ! is_array($cookies) || $cookies === []) {
            return null;
        }

        $valid = [];

        foreach ($cookies as $host => $hostCookies) {
            if (! is_string($host) || ! is_array($hostCookies)) {
                return null;
            }

            foreach ($hostCookies as $name => $cookie) {
                if (! is_string($name) || ! is_array($cookie) || ! is_string($cookie['value'] ?? null) || ! is_string($cookie['path'] ?? null)) {
                    return null;
                }

                $valid[$host][$name] = ['value' => $cookie['value'], 'path' => $cookie['path']];
            }
        }

        $this->transport->importCookies($valid);

        return new Session(
            $csrf,
            is_string($data['user_key'] ?? null) ? $data['user_key'] : '',
            is_numeric($data['created_at'] ?? null) ? (float) $data['created_at'] : 0.0,
        );
    }

    private function submitCredentials(TransportResponse $loginPage): TransportResponse
    {
        $form = $this->findLoginForm($loginPage->body);

        if (! $form instanceof HtmlForm) {
            throw new AuthenticationException(
                'Ista authentication failed at step "login page": login form not found in the response. The authentication flow of mijn.ista.nl may have changed.',
                AuthenticationStep::LoginPage,
                $loginPage->statusCode,
            );
        }

        $action = $this->resolveAction($form, $loginPage->url, AuthenticationStep::Credentials);

        $response = $this->request(
            TransportRequest::submitForm(
                $action,
                'credential submission',
                [
                    ...$form->hiddenFields(),
                    'username' => $this->username,
                    'password' => $this->password,
                ],
                $loginPage->url,
                retry: false,
            ),
            AuthenticationStep::Credentials,
        );

        if ($this->findLoginForm($response->body) instanceof HtmlForm) {
            throw new AuthenticationException(
                'Ista authentication failed at step "credential submission": the login form was returned again. The username or password was probably rejected.',
                AuthenticationStep::Credentials,
                $response->statusCode,
            );
        }

        return $response;
    }

    private function submitOidcCallback(TransportResponse $callbackPage): TransportResponse
    {
        $form = null;

        foreach (HtmlFormParser::forms($callbackPage->body) as $candidate) {
            if ($candidate->hiddenFields() !== []) {
                $form = $candidate;

                break;
            }
        }

        if (! $form instanceof HtmlForm) {
            throw new AuthenticationException(
                'Ista authentication failed at step "credential submission": OIDC callback form not found in the response. The authentication flow of mijn.ista.nl may have changed.',
                AuthenticationStep::Credentials,
                $callbackPage->statusCode,
            );
        }

        $action = $this->resolveAction($form, $callbackPage->url, AuthenticationStep::OidcCallback);

        return $this->request(
            TransportRequest::submitForm($action, 'OIDC callback', $form->hiddenFields(), $callbackPage->url),
            AuthenticationStep::OidcCallback,
        );
    }

    private function findLoginForm(string $html): ?HtmlForm
    {
        $fallback = null;

        foreach (HtmlFormParser::forms($html) as $form) {
            if ($form->id() === self::KEYCLOAK_FORM_ID) {
                return $form;
            }

            if ($fallback === null && $form->hasInputNamed('username') && $form->hasInputNamed('password')) {
                $fallback = $form;
            }
        }

        return $fallback;
    }

    /**
     * Resolves the form action against the page URL and refuses to post anywhere but the Ista hosts over https.
     */
    private function resolveAction(HtmlForm $form, string $pageUrl, AuthenticationStep $step): string
    {
        $action = $form->action();

        $url = $action === null
            ? $pageUrl
            : (string) UriResolver::resolve(new Uri($pageUrl), new Uri($action));

        $uri = new Uri($url);

        if ($uri->getScheme() !== 'https' || ! in_array(strtolower($uri->getHost()), self::TRUSTED_HOSTS, true)) {
            throw new AuthenticationException(
                sprintf('Ista authentication failed at step "%s": the form posts to an untrusted address. The authentication flow of mijn.ista.nl may have changed.', $step->value),
                $step,
            );
        }

        return $url;
    }

    private function isAuthenticatedPage(string $html): bool
    {
        return $this->csrfTokenFrom($html) !== null && $this->markerFrom($html);
    }

    private function markerFrom(string $html): bool
    {
        $marker = HtmlFormParser::inputByIdOrName($html, self::SESSION_MARKER_ID);

        return $marker !== null && ($marker['value'] ?? '') !== '';
    }

    private function csrfTokenFrom(string $html): ?string
    {
        $token = HtmlFormParser::metaContent($html, 'csrf-token');

        return $token === null || $token === '' ? null : $token;
    }

    private function extractSession(string $html): Session
    {
        $csrf = $this->csrfTokenFrom($html);

        if ($csrf === null) {
            throw new AuthenticationException(
                'Ista authentication failed at step "session establishment": CSRF token not found on the home page. The login probably did not complete or the HTML structure of mijn.ista.nl changed.',
                AuthenticationStep::Session,
            );
        }

        if (! $this->markerFrom($html)) {
            throw new AuthenticationException(
                'Ista authentication failed at step "session establishment": the home page does not look authenticated (session marker missing).',
                AuthenticationStep::Session,
            );
        }

        $userKey = HtmlFormParser::inputByIdOrName($html, self::USER_KEY_ID)['value'] ?? '';

        return new Session($csrf, $userKey, $this->transport->now());
    }

    private function request(TransportRequest $request, AuthenticationStep $step): TransportResponse
    {
        try {
            return $this->transport->send($request);
        } catch (HttpException $e) {
            $hint = $e->statusCode === 401 && $step === AuthenticationStep::LoginPage
                ? ' The server treated the request as a non-browser client.'
                : '';

            throw new AuthenticationException(
                sprintf('Ista authentication failed at step "%s" (HTTP %d).%s', $step->value, $e->statusCode, $hint),
                $step,
                $e->statusCode,
                $e,
            );
        }
    }
}
