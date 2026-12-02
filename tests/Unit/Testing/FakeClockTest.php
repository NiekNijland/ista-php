<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Tests\Unit\Testing;

use NiekNijland\Ista\Support\SystemClock;
use NiekNijland\Ista\Testing\FakeClock;
use PHPUnit\Framework\TestCase;

class FakeClockTest extends TestCase
{
    public function test_sleep_advances_time_and_records_calls(): void
    {
        $clock = new FakeClock(10.0);

        $clock->sleepMilliseconds(1500);
        $clock->sleepMilliseconds(500);

        $this->assertSame(12.0, $clock->now());
        $this->assertSame([1500, 500], $clock->getSleepCalls());

        $clock->setNow(100.0);
        $this->assertSame(100.0, $clock->now());
    }

    public function test_system_clock_reports_time_and_ignores_non_positive_sleeps(): void
    {
        $clock = new SystemClock;
        $before = $clock->now();

        $clock->sleepMilliseconds(0);
        $clock->sleepMilliseconds(-1);
        $clock->sleepMilliseconds(1);

        $this->assertGreaterThanOrEqual($before, $clock->now());
    }
}
