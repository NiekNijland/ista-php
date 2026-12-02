<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Support;

use SensitiveParameter;

/**
 * What a successful login yields besides the cookies held by the transport: the CSRF token that every
 * API call must echo in the X-CSRF-TOKEN-ista-NL_TP header. Treat it like a credential.
 */
readonly class Session
{
    public function __construct(
        #[SensitiveParameter]
        public string $csrfToken,
        public string $userKey = '',
        public float $createdAt = 0.0,
    ) {}
}
