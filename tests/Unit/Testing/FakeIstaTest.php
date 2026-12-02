<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Tests\Unit\Testing;

use DateTimeImmutable;
use NiekNijland\Ista\Exception\IstaException;
use NiekNijland\Ista\Testing\ConsumptionAverageResultFactory;
use NiekNijland\Ista\Testing\ConsumptionValuesResultFactory;
use NiekNijland\Ista\Testing\FakeIsta;
use NiekNijland\Ista\Testing\MonthlyConsumptionResultFactory;
use NiekNijland\Ista\Testing\ProfileFactory;
use NiekNijland\Ista\Testing\SettingsFactory;
use NiekNijland\Ista\Testing\UserValuesResultFactory;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class FakeIstaTest extends TestCase
{
    public function test_get_user_values_returns_seeded_result(): void
    {
        $fake = new FakeIsta;
        $expected = UserValuesResultFactory::make();
        $fake->seedUserValuesResult($expected);

        $result = $fake->getUserValues();

        $this->assertSame($expected, $result);
    }

    public function test_get_consumption_averages_returns_seeded_result(): void
    {
        $fake = new FakeIsta;
        $expected = ConsumptionAverageResultFactory::make();
        $fake->seedConsumptionAverageResult($expected);

        $result = $fake->getConsumptionAverages('CUST-123', new DateTimeImmutable, new DateTimeImmutable);

        $this->assertSame($expected, $result);
    }

    public function test_should_throw_causes_exception(): void
    {
        $fake = new FakeIsta;
        $fake->shouldThrow(new IstaException('Test error'));

        $this->expectException(IstaException::class);
        $this->expectExceptionMessage('Test error');

        $fake->getUserValues();
    }

    public function test_unseeded_get_user_values_throws(): void
    {
        $fake = new FakeIsta;

        $this->expectException(IstaException::class);
        $this->expectExceptionMessage('No UserValuesResult seeded');

        $fake->getUserValues();
    }

    public function test_unseeded_get_consumption_averages_throws(): void
    {
        $fake = new FakeIsta;

        $this->expectException(IstaException::class);
        $this->expectExceptionMessage('No ConsumptionAverageResult seeded');

        $fake->getConsumptionAverages('CUST-123', new DateTimeImmutable, new DateTimeImmutable);
    }

    public function test_assert_called(): void
    {
        $fake = new FakeIsta;
        $fake->seedUserValuesResult(UserValuesResultFactory::make());
        $fake->getUserValues();

        $fake->assertCalled('getUserValues');
        $this->addToAssertionCount(1);
    }

    public function test_assert_called_fails_when_not_called(): void
    {
        $fake = new FakeIsta;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Expected method [getUserValues] to have been called');

        $fake->assertCalled('getUserValues');
    }

    public function test_assert_not_called(): void
    {
        $fake = new FakeIsta;

        $fake->assertNotCalled('getUserValues');
        $this->addToAssertionCount(1);
    }

    public function test_assert_not_called_fails_when_called(): void
    {
        $fake = new FakeIsta;
        $fake->seedUserValuesResult(UserValuesResultFactory::make());
        $fake->getUserValues();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Expected method [getUserValues] to not have been called');

        $fake->assertNotCalled('getUserValues');
    }

    public function test_assert_called_times(): void
    {
        $fake = new FakeIsta;
        $fake->seedUserValuesResult(UserValuesResultFactory::make());
        $fake->seedUserValuesResult(UserValuesResultFactory::make());
        $fake->getUserValues();
        $fake->getUserValues();

        $fake->assertCalledTimes('getUserValues', 2);
        $this->addToAssertionCount(1);
    }

    public function test_assert_called_times_fails_with_wrong_count(): void
    {
        $fake = new FakeIsta;
        $fake->seedUserValuesResult(UserValuesResultFactory::make());
        $fake->getUserValues();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('called 1 time(s)');

        $fake->assertCalledTimes('getUserValues', 3);
    }

    public function test_recorded_calls_track_arguments(): void
    {
        $fake = new FakeIsta;
        $fake->seedConsumptionAverageResult(ConsumptionAverageResultFactory::make());

        $start = new DateTimeImmutable('2024-01-01');
        $end = new DateTimeImmutable('2024-12-31');
        $fake->getConsumptionAverages('CUST-123', $start, $end);

        $calls = $fake->getRecordedCalls();
        $this->assertCount(1, $calls);
        $this->assertSame('getConsumptionAverages', $calls[0]->method);
        $this->assertSame('CUST-123', $calls[0]->arguments[0]);
        $this->assertSame($start, $calls[0]->arguments[1]);
        $this->assertSame($end, $calls[0]->arguments[2]);
    }

    public function test_get_monthly_consumption_returns_seeded_result(): void
    {
        $fake = new FakeIsta;
        $expected = MonthlyConsumptionResultFactory::make();
        $fake->seedMonthlyConsumptionResult($expected);

        $result = $fake->getMonthlyConsumption('CUST-12345');

        $this->assertSame($expected, $result);
    }

    public function test_unseeded_get_monthly_consumption_throws(): void
    {
        $fake = new FakeIsta;

        $this->expectException(IstaException::class);
        $this->expectExceptionMessage('No MonthlyConsumptionResult seeded');

        $fake->getMonthlyConsumption('CUST-12345');
    }

    public function test_recorded_calls_track_monthly_consumption_arguments(): void
    {
        $fake = new FakeIsta;
        $fake->seedMonthlyConsumptionResult(MonthlyConsumptionResultFactory::make());
        $fake->getMonthlyConsumption('CUST-12345');

        $calls = $fake->getRecordedCalls();
        $this->assertCount(1, $calls);
        $this->assertSame('getMonthlyConsumption', $calls[0]->method);
        $this->assertSame('CUST-12345', $calls[0]->arguments[0]);
    }

    public function test_get_consumption_values_returns_seeded_result(): void
    {
        $fake = new FakeIsta;
        $expected = ConsumptionValuesResultFactory::make();
        $fake->seedConsumptionValuesResult($expected);

        $result = $fake->getConsumptionValues('CUST-12345', 2025, '2025-01-01T00:00:00', '2025-12-31T00:00:00');

        $this->assertSame($expected, $result);
    }

    public function test_unseeded_get_consumption_values_throws(): void
    {
        $fake = new FakeIsta;

        $this->expectException(IstaException::class);
        $this->expectExceptionMessage('No ConsumptionValuesResult seeded');

        $fake->getConsumptionValues('CUST-12345', 2025, '2025-01-01T00:00:00', '2025-12-31T00:00:00');
    }

    public function test_recorded_calls_track_consumption_values_arguments(): void
    {
        $fake = new FakeIsta;
        $fake->seedConsumptionValuesResult(ConsumptionValuesResultFactory::make());
        $fake->getConsumptionValues('CUST-12345', 2025, '2025-01-01T00:00:00', '2025-12-31T00:00:00');

        $calls = $fake->getRecordedCalls();
        $this->assertCount(1, $calls);
        $this->assertSame('getConsumptionValues', $calls[0]->method);
        $this->assertSame('CUST-12345', $calls[0]->arguments[0]);
        $this->assertSame(2025, $calls[0]->arguments[1]);
        $this->assertSame('2025-01-01T00:00:00', $calls[0]->arguments[2]);
        $this->assertSame('2025-12-31T00:00:00', $calls[0]->arguments[3]);
    }

    public function test_seeded_profile_and_settings_are_returned_once(): void
    {
        $fake = new FakeIsta;
        $fake->seedProfile(ProfileFactory::make(givenName: 'Piet'))->seedSettings(SettingsFactory::make(culture: 'en-US'));

        $this->assertSame('Piet', $fake->getProfile()->givenName);
        $this->assertSame('en-US', $fake->getSettings()->culture);
        $fake->assertCalledTimes('getProfile', 1);
        $fake->assertCalledTimes('getSettings', 1);
    }

    public function test_unseeded_profile_and_settings_throw(): void
    {
        $fake = new FakeIsta;

        try {
            $fake->getProfile();
            $this->fail('Expected an IstaException');
        } catch (IstaException $e) {
            $this->assertStringContainsString('No Profile seeded', $e->getMessage());
        }

        $this->expectExceptionMessage('No Settings seeded');
        $fake->getSettings();
    }

    public function test_should_throw_applies_to_profile_settings_and_refresh(): void
    {
        $fake = new FakeIsta;
        $fake->shouldThrow(new IstaException('boom'));

        foreach ([static fn (): mixed => $fake->getProfile(), static fn (): mixed => $fake->getSettings(), static function () use ($fake): void {
            $fake->refreshSession();
        }] as $call) {
            try {
                $call();
                $this->fail('Expected an IstaException');
            } catch (IstaException $e) {
                $this->assertSame('boom', $e->getMessage());
            }
        }
    }

    public function test_refresh_session_is_recorded(): void
    {
        $fake = new FakeIsta;
        $fake->refreshSession();

        $fake->assertCalled('refreshSession');
        $this->assertCount(1, $fake->getRecordedCalls());
    }

    public function test_stats_can_be_seeded_read_and_reset(): void
    {
        $fake = new FakeIsta;
        $fake->seedStats(['requests' => 5, 'retries' => 2, 'last_request_at' => 12.5]);

        $stats = $fake->getStats();
        $this->assertSame(5, $stats['requests']);
        $this->assertSame(2, $stats['retries']);
        $this->assertSame(12.5, $stats['last_request_at']);
        $this->assertSame(0, $stats['successes']);

        $fake->resetSession();
        $this->assertSame(1, $fake->getStats()['session_resets']);

        $fake->resetStats();
        $this->assertSame(0, $fake->getStats()['requests']);
        $this->assertNull($fake->getStats()['last_request_at']);
        $fake->assertCalled('resetStats');
        $fake->assertCalled('resetSession');
    }

    public function test_recorded_call_for_averages_includes_the_language(): void
    {
        $fake = new FakeIsta;
        $fake->seedConsumptionAverageResult(ConsumptionAverageResultFactory::make());
        $fake->getConsumptionAverages('CUST-12345', new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-12-31'), 'en');

        $this->assertSame('en', $fake->getRecordedCalls()[0]->arguments[3]);
    }
}
