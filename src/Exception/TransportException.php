<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Exception;

use Throwable;

/**
 * The request never produced an HTTP response (DNS, connect, TLS, timeout), or the redirect chain was broken.
 */
class TransportException extends IstaException
{
    public function __construct(
        string $message,
        public readonly string $step,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
