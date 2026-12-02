<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Support;

interface ClockInterface
{
    public function sleepMilliseconds(int $milliseconds): void;

    /**
     * Current unix time in seconds, with fractions.
     */
    public function now(): float;
}
