<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Exception;

use Throwable;

class RateLimitException extends HttpException
{
    public function __construct(
        string $message,
        string $step,
        public readonly ?int $retryAfterSeconds = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 429, $step, $previous);
    }
}
