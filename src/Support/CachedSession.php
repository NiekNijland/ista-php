<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Support;

/**
 * Raw cache payload of a stored session, validated by the Authenticator before use.
 */
readonly class CachedSession
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(public array $data) {}
}
