<?php

declare(strict_types=1);

namespace NiekNijland\Ista;

use DateTimeImmutable;
use NiekNijland\Ista\Data\ConsumptionAverageResult;
use NiekNijland\Ista\Data\ConsumptionValuesResult;
use NiekNijland\Ista\Data\MonthlyConsumptionResult;
use NiekNijland\Ista\Data\Profile;
use NiekNijland\Ista\Data\Settings;
use NiekNijland\Ista\Data\UserValuesResult;
use NiekNijland\Ista\Exception\IstaException;

interface IstaInterface
{
    /**
     * @throws IstaException
     */
    public function getUserValues(): UserValuesResult;

    /**
     * @throws IstaException
     */
    public function getConsumptionAverages(string $cuid, DateTimeImmutable $start, DateTimeImmutable $end, string $language = 'nl'): ConsumptionAverageResult;

    /**
     * @throws IstaException
     */
    public function getMonthlyConsumption(string $cuid): MonthlyConsumptionResult;

    /**
     * @throws IstaException
     */
    public function getConsumptionValues(string $cuid, int $year, string $start, string $end): ConsumptionValuesResult;

    /**
     * Reads the account profile (name, username, e-mail, phone). Read-only; the password is never returned.
     *
     * @throws IstaException
     */
    public function getProfile(): Profile;

    /**
     * Reads the server-side settings (display language and the available languages). Read-only.
     *
     * @throws IstaException
     */
    public function getSettings(): Settings;

    /**
     * Extends the session, as the portal does every ten minutes. The client also does this on its own.
     *
     * @throws IstaException
     */
    public function refreshSession(): void;

    /**
     * Request statistics since construction or the last resetStats().
     *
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
    public function getStats(): array;

    /**
     * Zeroes the stats, which also reopens the request window (maxRequestsPerWindow).
     */
    public function resetStats(): void;

    /**
     * Clears the session cookies held by the client instance. The cached JWT is left alone.
     */
    public function resetSession(): void;
}
