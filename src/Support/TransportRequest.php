<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Support;

use SensitiveParameter;

readonly class TransportRequest
{
    /**
     * @param  string  $step  Human readable label used in exceptions, for example "login page".
     * @param  array<string, string>|null  $formParams
     * @param  array<string, mixed>|null  $jsonPayload
     * @param  string|null  $referer  Page the request originates from; null for a typed navigation.
     * @param  bool  $retry  Whether transport errors and 403/429/5xx may be retried. Disable for requests that must not be replayed, such as a credential POST.
     */
    private function __construct(
        public string $method,
        public string $url,
        public string $step,
        public RequestKind $kind,
        public ?array $formParams = null,
        public ?array $jsonPayload = null,
        public ?string $referer = null,
        public bool $retry = true,
        #[SensitiveParameter]
        public ?string $csrfToken = null,
    ) {}

    public static function navigate(string $url, string $step, ?string $referer = null): self
    {
        return new self('GET', $url, $step, RequestKind::Navigation, referer: $referer);
    }

    /**
     * @param  array<string, string>  $formParams
     */
    public static function submitForm(string $url, string $step, array $formParams, string $referer, bool $retry = true): self
    {
        return new self('POST', $url, $step, RequestKind::FormSubmission, formParams: $formParams, referer: $referer, retry: $retry);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function api(string $url, string $step, array $payload, string $csrfToken): self
    {
        return new self('POST', $url, $step, RequestKind::Api, jsonPayload: $payload, csrfToken: $csrfToken);
    }

    /**
     * GET on the API without CSRF header, as the portal itself does for the session refresh.
     */
    public static function apiGet(string $url, string $step): self
    {
        return new self('GET', $url, $step, RequestKind::Api);
    }

    /**
     * Authenticated page GET (an HTML page of the portal), sent as a same-origin navigation.
     */
    public static function page(string $url, string $step, string $referer): self
    {
        return new self('GET', $url, $step, RequestKind::Navigation, referer: $referer);
    }

    /**
     * Follows a redirect: 301/302/303 turn into a body-less GET navigation, 307/308 replay the request.
     */
    public function redirectedTo(string $url, int $statusCode): self
    {
        $replay = $statusCode === 307 || $statusCode === 308 || $this->method === 'GET';

        if ($replay) {
            return new self($this->method, $url, $this->step, $this->kind, $this->formParams, $this->jsonPayload, $this->referer, $this->retry, $this->csrfToken);
        }

        return new self('GET', $url, $this->step, RequestKind::Navigation, referer: $this->referer, retry: $this->retry);
    }

    public function hasBody(): bool
    {
        return $this->formParams !== null || $this->jsonPayload !== null;
    }
}
