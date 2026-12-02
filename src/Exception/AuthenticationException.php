<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Exception;

use NiekNijland\Ista\Support\AuthenticationStep;
use Throwable;

/**
 * The login flow of mijn.ista.nl failed. States which step failed and, when there was one, the HTTP status.
 * Never carries credentials, cookies, tokens or response bodies.
 */
class AuthenticationException extends IstaException
{
    public function __construct(
        string $message,
        public readonly AuthenticationStep $step,
        public readonly ?int $statusCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode ?? 0, $previous);
    }
}
