<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Exception;

use Throwable;

/**
 * The server answered with a non-success HTTP status. Never carries the response body, request body, cookies or tokens.
 */
class HttpException extends IstaException
{
    public function __construct(
        string $message,
        public readonly int $statusCode,
        public readonly string $step,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }
}
