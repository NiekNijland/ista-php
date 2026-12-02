<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Exception;

use Throwable;

/**
 * HTTP 425: the server is still preparing the data (MonthValues does this for minutes after a first request).
 */
class NotReadyException extends HttpException
{
    public function __construct(
        string $message,
        string $step,
        public readonly ?int $retryAfterSeconds = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 425, $step, $previous);
    }
}
