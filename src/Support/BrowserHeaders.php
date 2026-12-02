<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Support;

/**
 * The single place that decides which headers a request carries.
 *
 * mijn.ista.nl answers 401 with an empty body to any request that lacks browser navigation headers
 * (verified 2026-12-02: Sec-Fetch-Mode and friends are what matters, a bare User-Agent is not enough).
 */
class BrowserHeaders
{
    public const string USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private const string DOCUMENT_ACCEPT = 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8';

    private const string API_ORIGIN = 'https://mijn.ista.nl';

    /**
     * Static constant from the portal's own JavaScript (base64 of a joke string), not a secret.
     */
    public const string API_AUTHORIZATION = 'Bearer aSB3YW50IGEgdGFzdHkgY29va2ll';

    public const string CSRF_HEADER = 'X-CSRF-TOKEN-ista-NL_TP';

    /**
     * @param  array<string, string>  $overrides  Merged over the defaults, header names compared case-insensitively.
     * @return array<string, string>
     */
    public static function for(TransportRequest $request, array $overrides = []): array
    {
        $headers = [
            'User-Agent' => self::USER_AGENT,
            'Accept-Language' => 'nl-NL,nl;q=0.9,en-US;q=0.8,en;q=0.7',
            ...match ($request->kind) {
                RequestKind::Navigation, RequestKind::FormSubmission => self::navigationHeaders($request),
                RequestKind::Api => self::apiHeaders($request),
            },
        ];

        return self::merge($headers, $overrides);
    }

    /**
     * @return array<string, string>
     */
    private static function navigationHeaders(TransportRequest $request): array
    {
        $headers = [
            'Accept' => self::DOCUMENT_ACCEPT,
            'Upgrade-Insecure-Requests' => '1',
            'Sec-Fetch-Dest' => 'document',
            'Sec-Fetch-Mode' => 'navigate',
            'Sec-Fetch-Site' => self::fetchSite($request->url, $request->referer),
            'Sec-Fetch-User' => '?1',
        ];

        if ($request->referer !== null) {
            $headers['Referer'] = $request->referer;
        }

        if ($request->kind === RequestKind::FormSubmission && $request->referer !== null) {
            $headers['Origin'] = self::originOf($request->referer);
        }

        return $headers;
    }

    /**
     * @return array<string, string>
     */
    private static function apiHeaders(TransportRequest $request): array
    {
        $headers = [
            'Accept' => 'application/json, text/plain, */*',
            'Content-Type' => 'application/json',
            'Authorization' => self::API_AUTHORIZATION,
            'Origin' => self::API_ORIGIN,
            'Referer' => self::API_ORIGIN.'/Home',
            'Sec-Fetch-Dest' => 'empty',
            'Sec-Fetch-Mode' => 'cors',
            'Sec-Fetch-Site' => 'same-origin',
        ];

        if ($request->csrfToken !== null) {
            $headers[self::CSRF_HEADER] = $request->csrfToken;
        }

        return $headers;
    }

    private static function fetchSite(string $url, ?string $referer): string
    {
        if ($referer === null) {
            return 'none';
        }

        return self::originOf($url) === self::originOf($referer) ? 'same-origin' : 'cross-site';
    }

    private static function originOf(string $url): string
    {
        $parts = parse_url($url);
        $origin = strtolower(($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? ''));

        return isset($parts['port']) ? $origin.':'.$parts['port'] : $origin;
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private static function merge(array $headers, array $overrides): array
    {
        foreach ($overrides as $name => $value) {
            foreach (array_keys($headers) as $existing) {
                if (strcasecmp($existing, $name) === 0) {
                    unset($headers[$existing]);
                }
            }

            $headers[$name] = $value;
        }

        return $headers;
    }
}
