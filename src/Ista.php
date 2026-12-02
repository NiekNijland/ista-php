<?php

declare(strict_types=1);

namespace NiekNijland\Ista;

use Closure;
use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use JsonException;
use NiekNijland\Ista\Data\ConsumptionAverageResult;
use NiekNijland\Ista\Data\ConsumptionValuesResult;
use NiekNijland\Ista\Data\MonthlyConsumptionResult;
use NiekNijland\Ista\Data\Profile;
use NiekNijland\Ista\Data\Settings;
use NiekNijland\Ista\Data\UserValuesResult;
use NiekNijland\Ista\Exception\AuthenticationException;
use NiekNijland\Ista\Exception\ConfigurationException;
use NiekNijland\Ista\Exception\HttpException;
use NiekNijland\Ista\Exception\IstaException;
use NiekNijland\Ista\Exception\NotReadyException;
use NiekNijland\Ista\Exception\TransportException;
use NiekNijland\Ista\Support\AuthenticationStep;
use NiekNijland\Ista\Support\Authenticator;
use NiekNijland\Ista\Support\CacheStore;
use NiekNijland\Ista\Support\ClockInterface;
use NiekNijland\Ista\Support\HttpTransport;
use NiekNijland\Ista\Support\PortalPages;
use NiekNijland\Ista\Support\Session;
use NiekNijland\Ista\Support\TransportRequest;
use Psr\SimpleCache\CacheInterface;
use SensitiveParameter;

class Ista implements IstaInterface
{
    private const string BASE_URL = 'https://mijn.ista.nl';

    private const string USER_VALUES_URL = self::BASE_URL.'/api/Values/UserValues';

    private const string CONSUMPTION_AVERAGES_URL = self::BASE_URL.'/api/Values/ConsumptionAverages';

    private const string CONSUMPTION_VALUES_URL = self::BASE_URL.'/api/Values/ConsumptionValues';

    private const string MONTH_VALUES_URL = self::BASE_URL.'/api/Consumption/MonthValues';

    private const string REFRESH_URL = self::BASE_URL.'/api/Authorization/RefreshToken';

    private const string PROFILE_URL = self::BASE_URL.'/profile';

    private const string SETTINGS_URL = self::BASE_URL.'/Settings';

    private const int REFRESH_INTERVAL_SECONDS = 600;

    private const int MONTH_VALUES_INITIAL_DELAY_MILLISECONDS = 2000;

    private const int MONTH_VALUES_MAX_DELAY_MILLISECONDS = 15000;

    private readonly Authenticator $authenticator;

    private readonly CacheStore $cacheStore;

    private readonly HttpTransport $transport;

    private ?Session $session = null;

    private bool $sessionFromCache = false;

    private float $lastRefreshAt = 0.0;

    /**
     * @param  array<string, string>  $defaultHeaders  Merged over the browser headers sent on every request.
     * @param  int  $monthlyMaxAttempts  How often getMonthlyConsumption() polls while the server is still preparing the data.
     *
     * @throws ConfigurationException
     */
    public function __construct(
        private readonly string $username,
        #[SensitiveParameter]
        private readonly string $password,
        ?ClientInterface $httpClient = null,
        ?CacheInterface $cache = null,
        int $cacheTtl = 3600,
        float $requestTimeoutSeconds = 10.0,
        int $maxRetries = 0,
        int $retryDelayMilliseconds = 200,
        array $defaultHeaders = [],
        ?ClockInterface $clock = null,
        int $requestDelayMilliseconds = 0,
        int $requestDelayJitterMilliseconds = 0,
        int $maxRequestsPerWindow = 0,
        ?string $proxyUrl = null,
        private readonly int $monthlyMaxAttempts = 10,
    ) {
        if ($requestTimeoutSeconds <= 0) {
            throw new ConfigurationException('requestTimeoutSeconds must be greater than 0');
        }

        if ($maxRetries < 0) {
            throw new ConfigurationException('maxRetries must be 0 or greater');
        }

        if ($retryDelayMilliseconds < 0) {
            throw new ConfigurationException('retryDelayMilliseconds must be 0 or greater');
        }

        if ($requestDelayMilliseconds < 0) {
            throw new ConfigurationException('requestDelayMilliseconds must be 0 or greater');
        }

        if ($requestDelayJitterMilliseconds < 0) {
            throw new ConfigurationException('requestDelayJitterMilliseconds must be 0 or greater');
        }

        if ($maxRequestsPerWindow < 0) {
            throw new ConfigurationException('maxRequestsPerWindow must be 0 or greater');
        }

        if ($monthlyMaxAttempts < 1) {
            throw new ConfigurationException('monthlyMaxAttempts must be 1 or greater');
        }

        if ($proxyUrl !== null) {
            $parts = parse_url($proxyUrl);

            if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
                throw new ConfigurationException('proxyUrl must be a valid URL with a scheme and host');
            }
        }

        $this->cacheStore = new CacheStore($cache, $cacheTtl);
        $this->transport = new HttpTransport(
            httpClient: $httpClient ?? new Client,
            maxRetries: $maxRetries,
            retryDelayMilliseconds: $retryDelayMilliseconds,
            defaultHeaders: $defaultHeaders,
            clock: $clock,
            requestDelayMilliseconds: $requestDelayMilliseconds,
            requestDelayJitterMilliseconds: $requestDelayJitterMilliseconds,
            maxRequestsPerWindow: $maxRequestsPerWindow,
            proxyUrl: $proxyUrl,
            timeoutSeconds: $requestTimeoutSeconds,
        );
        $this->authenticator = new Authenticator(
            $this->transport,
            $this->cacheStore,
            $this->username,
            $this->password,
        );
    }

    public function getStats(): array
    {
        return $this->transport->getStats();
    }

    public function resetStats(): void
    {
        $this->transport->resetStats();
    }

    public function resetSession(): void
    {
        $this->transport->resetSession();
        $this->session = null;
        $this->sessionFromCache = false;
        $this->authenticator->forgetCachedSession();
    }

    public function refreshSession(): void
    {
        $session = $this->session();

        $this->transport->send(TransportRequest::apiGet(self::REFRESH_URL, 'RefreshToken'));
        $this->lastRefreshAt = $this->transport->now();
        $this->authenticator->rememberSession($session);
    }

    public function getUserValues(): UserValuesResult
    {
        $cached = $this->cacheStore->fetch(
            'ista:user-values',
            static fn (array $data): UserValuesResult => UserValuesResult::fromArray($data),
        );

        if ($cached instanceof UserValuesResult) {
            return $cached;
        }

        $body = $this->withSession(function (Session $session): array {
            $body = $this->postJson($session, 'UserValues', self::USER_VALUES_URL, []);

            if (($body['Cus'] ?? []) === [] && $this->sessionFromCache) {
                throw new HttpException('Ista UserValues request returned no customers for a cached session.', 401, 'UserValues');
            }

            return $body;
        });

        $result = UserValuesResult::fromArray($body);

        $this->cacheStore->store('ista:user-values', $result->toArray());

        return $result;
    }

    public function getConsumptionAverages(string $cuid, DateTimeImmutable $start, DateTimeImmutable $end, string $language = 'nl'): ConsumptionAverageResult
    {
        $cacheKey = 'ista:consumption-averages:'.$cuid.':'.$start->format('Y-m-d').':'.$end->format('Y-m-d');

        $cached = $this->cacheStore->fetch(
            $cacheKey,
            static fn (array $data): ConsumptionAverageResult => ConsumptionAverageResult::fromArray($data),
        );

        if ($cached instanceof ConsumptionAverageResult) {
            return $cached;
        }

        $body = $this->withSession(fn (Session $session): array => $this->postJson($session, 'ConsumptionAverages', self::CONSUMPTION_AVERAGES_URL, [
            'LANG' => $language,
            'Cuid' => $cuid,
            'PAR' => [
                'start' => $start->format('Y-m-d'),
                'end' => $end->format('Y-m-d'),
                'cuid' => $cuid,
            ],
        ]));

        $result = ConsumptionAverageResult::fromArray($body);

        $this->cacheStore->store($cacheKey, $result->toArray());

        return $result;
    }

    public function getMonthlyConsumption(string $cuid): MonthlyConsumptionResult
    {
        $cacheKey = 'ista:monthly-consumption:'.$cuid;

        $cached = $this->cacheStore->fetch(
            $cacheKey,
            static fn (array $data): MonthlyConsumptionResult => MonthlyConsumptionResult::fromArray($data),
        );

        if ($cached instanceof MonthlyConsumptionResult) {
            return $cached;
        }

        $result = $this->pollMonthValues($cuid);

        if ($result->hasMonths >= $result->showMonths) {
            $this->cacheStore->store($cacheKey, $result->toArray());
        }

        return $result;
    }

    public function getConsumptionValues(string $cuid, int $year, string $start, string $end): ConsumptionValuesResult
    {
        $cacheKey = 'ista:consumption-values:'.$cuid.':'.$year.':'.$start.':'.$end;

        $cached = $this->cacheStore->fetch(
            $cacheKey,
            static fn (array $data): ConsumptionValuesResult => ConsumptionValuesResult::fromArray($data),
        );

        if ($cached instanceof ConsumptionValuesResult) {
            return $cached;
        }

        $body = $this->withSession(fn (Session $session): array => $this->postJson($session, 'ConsumptionValues', self::CONSUMPTION_VALUES_URL, [
            'Cuid' => $cuid,
            'Billingperiod' => [
                'y' => $year,
                's' => $start,
                'e' => $end,
            ],
        ]));

        $result = ConsumptionValuesResult::fromArray($body);

        $this->cacheStore->store($cacheKey, $result->toArray());

        return $result;
    }

    public function getProfile(): Profile
    {
        return PortalPages::profile($this->withSession(fn (Session $session): string => $this->getPage('profile', self::PROFILE_URL)));
    }

    public function getSettings(): Settings
    {
        return PortalPages::settings($this->withSession(fn (Session $session): string => $this->getPage('settings', self::SETTINGS_URL)));
    }

    /**
     * MonthValues answers 425 while the server prepares the data and may then deliver it in growing partial
     * responses (hs of sh months). Polls with the portal's own back-off (2 s doubling to 15 s, Retry-After wins)
     * until the data is complete; a partial result is returned when the attempts run out, 425 only when nothing arrived.
     */
    private function pollMonthValues(string $cuid): MonthlyConsumptionResult
    {
        $delay = self::MONTH_VALUES_INITIAL_DELAY_MILLISECONDS;
        $latest = null;

        for ($attempt = 1; $attempt <= $this->monthlyMaxAttempts; $attempt++) {
            $retryAfter = null;

            try {
                $body = $this->withSession(fn (Session $session): array => $this->postJson($session, 'MonthValues', self::MONTH_VALUES_URL, ['Cuid' => $cuid]));
                $latest = MonthlyConsumptionResult::fromArray($body);

                if ($latest->hasMonths >= $latest->showMonths) {
                    return $latest;
                }
            } catch (NotReadyException $e) {
                if ($attempt === $this->monthlyMaxAttempts && ! $latest instanceof MonthlyConsumptionResult) {
                    throw $e;
                }

                $retryAfter = $e->retryAfterSeconds;
            }

            if ($attempt < $this->monthlyMaxAttempts) {
                $this->transport->sleepMilliseconds(max($delay, min(($retryAfter ?? 0) * 1000, self::MONTH_VALUES_MAX_DELAY_MILLISECONDS)));
                $delay = min($delay * 2, self::MONTH_VALUES_MAX_DELAY_MILLISECONDS);
            }
        }

        if (! $latest instanceof MonthlyConsumptionResult) {
            throw new NotReadyException('Ista MonthValues request did not deliver data within the allowed attempts.', 'MonthValues');
        }

        return $latest;
    }

    private function session(): Session
    {
        if ($this->session instanceof Session) {
            return $this->session;
        }

        $restored = $this->authenticator->restoreCachedSession();

        $this->sessionFromCache = $restored instanceof Session;
        $this->session = $restored ?? $this->authenticator->login();
        $this->lastRefreshAt = $this->session->createdAt;

        return $this->session;
    }

    /**
     * Runs an operation that needs the session. A 401 means the session is gone: log in again exactly once and run
     * the operation once more (counted as a retry in the stats); a second 401 is an authentication failure, never a loop.
     *
     * @template T
     *
     * @param  Closure(Session): T  $operation
     * @return T
     */
    private function withSession(Closure $operation): mixed
    {
        try {
            return $operation($this->freshSession());
        } catch (HttpException $e) {
            if ($e->statusCode !== 401) {
                throw $e;
            }
        }

        $this->transport->recordRetry();
        $this->session = null;
        $this->sessionFromCache = false;
        $this->authenticator->forgetCachedSession();
        $this->session = $this->authenticator->login();
        $this->lastRefreshAt = $this->session->createdAt;

        try {
            return $operation($this->session);
        } catch (HttpException $e) {
            if ($e->statusCode !== 401) {
                throw $e;
            }

            throw new AuthenticationException(
                sprintf('Ista authentication failed: the %s request was rejected with HTTP 401 right after a fresh login.', $e->step),
                AuthenticationStep::Session,
                401,
                $e,
            );
        }
    }

    /**
     * The portal refreshes its session every ten minutes; do the same before a call when the session got old.
     */
    private function freshSession(): Session
    {
        $session = $this->session();

        if ($this->transport->now() - $this->lastRefreshAt >= self::REFRESH_INTERVAL_SECONDS) {
            try {
                $this->transport->send(TransportRequest::apiGet(self::REFRESH_URL, 'RefreshToken'));
                $this->authenticator->rememberSession($session);
            } catch (HttpException|TransportException) {
                // The operation itself reports an expired session with a 401 and triggers the single re-login.
            }

            $this->lastRefreshAt = $this->transport->now();
        }

        return $session;
    }

    private function getPage(string $step, string $url): string
    {
        $response = $this->transport->send(TransportRequest::page($url, $step, self::BASE_URL.'/Home'));

        if (parse_url($response->url, PHP_URL_HOST) !== 'mijn.ista.nl') {
            throw new HttpException(sprintf('Ista %s request was sent to the login page: the session is not valid.', $step), 401, $step);
        }

        return $response->body;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function postJson(Session $session, string $step, string $url, array $payload): array
    {
        $response = $this->transport->send(TransportRequest::api($url, $step, $payload, $session->csrfToken));

        if ($response->statusCode === 204 || trim($response->body) === '') {
            return [];
        }

        try {
            $data = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new IstaException('Failed to decode API response: '.$e->getMessage(), 0, $e);
        }

        if (! is_array($data)) {
            throw new IstaException('API did not return a valid response.');
        }

        /** @var array<string, mixed> $data */
        return $data;
    }
}
