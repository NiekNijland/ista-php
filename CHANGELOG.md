# Changelog

All notable changes to `ista-php` will be documented in this file.

## Unreleased

## v0.2.0 - 2026-12-02

### Fixed

- Login works against the current mijn.ista.nl again: the entry point is `/home/login`, every request carries browser navigation headers (the portal answers an empty HTTP 401 without them), the redirect chain to Keycloak is followed, form actions are entity-decoded and extracted independent of attribute order.
- The API follows the new session model: cookie session, `Authorization: Bearer` constant, `X-CSRF-TOKEN-ista-NL_TP` header taken from the authenticated page, `{}` body for UserValues, new ConsumptionAverages payload (`LANG`, `Cuid`, `PAR`).
- MonthValues handles HTTP 425 with the portal's own polling backoff.

### Added

- Shared resilience transport: `maxRetries`, `retryDelayMilliseconds`, `requestTimeoutSeconds`, `defaultHeaders`, `clock`, `requestDelayMilliseconds`, `requestDelayJitterMilliseconds`, `maxRequestsPerWindow`, `proxyUrl`, `monthlyMaxAttempts`; `getStats()`, `resetStats()`, `resetSession()` on the client, interface and `FakeIsta`; `Testing\FakeClock`.
- `getProfile()`, `getSettings()`, `refreshSession()`; `Profile`, `Settings`, `Culture`; `UserValuesResult::$userKey`.
- Typed exceptions: `AuthenticationException`, `HttpException`, `NotFoundException`, `GoneException`, `RateLimitException`, `NotReadyException`, `TransportException`, `RequestLimitException`, `ConfigurationException`.
- Session (cookies and CSRF token) is cached in the PSR-16 cache under `ista:session`; an expired session triggers exactly one re-login.

### Changed

- Breaking: `Support\JwtToken` and the `ista:jwt` cache key are gone (there is no JWT any more); `Support\Authenticator` now takes an `HttpTransport` and returns a `Session`.
- `getConsumptionAverages()` has an optional `$language` argument.
- CI runs on PHP 8.4 and 8.5, PHPStan uses strict rules, `composer validate --strict` is part of the checks.

## v0.1.0 - 2026-03-14

Initial version
