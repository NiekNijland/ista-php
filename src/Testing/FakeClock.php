<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Testing;

use NiekNijland\Ista\Support\ClockInterface;

class FakeClock implements ClockInterface
{
    /** @var list<int> */
    private array $sleepCalls = [];

    public function __construct(private float $now = 0.0) {}

    public function sleepMilliseconds(int $milliseconds): void
    {
        $this->sleepCalls[] = $milliseconds;
        $this->now += $milliseconds / 1000;
    }

    public function now(): float
    {
        return $this->now;
    }

    public function setNow(float $now): void
    {
        $this->now = $now;
    }

    /**
     * @return list<int>
     */
    public function getSleepCalls(): array
    {
        return $this->sleepCalls;
    }
}
