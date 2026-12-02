<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Support;

readonly class TransportResponse
{
    public function __construct(
        public int $statusCode,
        public string $body,
        public string $url,
    ) {}
}
