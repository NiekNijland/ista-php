<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Support;

/**
 * Minimal per-host cookie jar. mijn.ista.nl and login.ista.com each keep their own cookies and must not see each other's.
 */
class CookieStore
{
    /** @var array<string, array<string, array{value: string, path: string}>> */
    private array $cookies = [];

    /**
     * @param  list<string>  $setCookieHeaders
     */
    public function capture(string $url, array $setCookieHeaders, float $now): void
    {
        $host = $this->hostOf($url);

        if ($host === '') {
            return;
        }

        foreach ($setCookieHeaders as $header) {
            $parts = array_map(trim(...), explode(';', $header));
            $nameValue = explode('=', array_shift($parts), 2);
            $name = trim($nameValue[0]);

            if ($name === '') {
                continue;
            }

            $value = trim($nameValue[1] ?? '');
            $path = '/';
            $remove = $value === '';

            foreach ($parts as $attribute) {
                $pair = explode('=', $attribute, 2);
                $attributeName = strtolower(trim($pair[0]));
                $attributeValue = trim($pair[1] ?? '');

                if ($attributeName === 'path' && str_starts_with($attributeValue, '/')) {
                    $path = $attributeValue;
                } elseif ($attributeName === 'max-age' && is_numeric($attributeValue) && (int) $attributeValue <= 0) {
                    $remove = true;
                } elseif ($attributeName === 'expires') {
                    $expiresAt = strtotime($attributeValue);

                    if ($expiresAt !== false && $expiresAt < $now) {
                        $remove = true;
                    }
                }
            }

            if ($remove) {
                unset($this->cookies[$host][$name]);

                continue;
            }

            $this->cookies[$host][$name] = ['value' => $value, 'path' => $path];
        }
    }

    public function headerFor(string $url): ?string
    {
        $host = $this->hostOf($url);
        $requestPath = (string) parse_url($url, PHP_URL_PATH);

        if ($requestPath === '') {
            $requestPath = '/';
        }

        $matching = [];

        foreach ($this->cookies[$host] ?? [] as $name => $cookie) {
            if ($this->pathMatches($requestPath, $cookie['path'])) {
                $matching[] = ['name' => $name, 'value' => $cookie['value'], 'length' => strlen($cookie['path'])];
            }
        }

        if ($matching === []) {
            return null;
        }

        usort($matching, static fn (array $a, array $b): int => $b['length'] <=> $a['length']);

        return implode('; ', array_map(
            static fn (array $cookie): string => $cookie['name'].'='.$cookie['value'],
            $matching,
        ));
    }

    /**
     * @return array<string, array<string, array{value: string, path: string}>>
     */
    public function toArray(): array
    {
        return $this->cookies;
    }

    /**
     * @param  array<string, array<string, array{value: string, path: string}>>  $cookies
     */
    public function replaceWith(array $cookies): void
    {
        $this->cookies = $cookies;
    }

    public function clear(): void
    {
        $this->cookies = [];
    }

    public function isEmpty(): bool
    {
        return $this->cookies === [];
    }

    private function hostOf(string $url): string
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST));
    }

    private function pathMatches(string $requestPath, string $cookiePath): bool
    {
        if ($requestPath === $cookiePath) {
            return true;
        }

        return str_starts_with($requestPath, rtrim($cookiePath, '/').'/');
    }
}
