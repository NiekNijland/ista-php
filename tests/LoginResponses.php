<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Tests;

use GuzzleHttp\Psr7\Response;

/**
 * The canned login chain, shaped like the live flow of 2026-12-02 (placeholders instead of real values).
 */
final class LoginResponses
{
    public const string AUTH_URL = 'https://login.ista.com/realms/portal_nl/protocol/openid-connect/auth?client_id=mijnista&redirect_uri=https%3A%2F%2Fmijn.ista.nl%2Fsignin-oidc&response_type=code&scope=openid%20profile&code_challenge=CHALLENGE-PLACEHOLDER&code_challenge_method=S256&response_mode=form_post&nonce=NONCE-PLACEHOLDER&state=STATE-PLACEHOLDER';

    public static function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/Fixtures/'.$name);
    }

    /**
     * Entry redirect, Keycloak login page, form_post page, home page.
     *
     * @return list<Response>
     */
    public static function successful(): array
    {
        return [
            self::entryRedirect(),
            self::loginPage(),
            self::callbackPage(),
            self::homePage(),
        ];
    }

    public static function entryRedirect(): Response
    {
        return new Response(302, [
            'Location' => self::AUTH_URL,
            'Set-Cookie' => ['.AspNetCore.Correlation.PLACEHOLDER=PLACEHOLDER; path=/signin-oidc; secure; samesite=none; httponly'],
        ]);
    }

    public static function loginPage(): Response
    {
        return new Response(200, [
            'Set-Cookie' => [
                'AUTH_SESSION_ID=PLACEHOLDER; Path=/realms/portal_nl/; Secure; HttpOnly',
                'KC_RESTART=PLACEHOLDER; Path=/realms/portal_nl/; Secure; HttpOnly',
            ],
        ], self::fixture('keycloak-login-form.html'));
    }

    public static function callbackPage(): Response
    {
        return new Response(200, [], self::fixture('oidc-callback.html'));
    }

    public static function homePage(): Response
    {
        return new Response(200, [
            'Set-Cookie' => ['.AspNetCore.Cookies=PLACEHOLDER; path=/; secure; httponly'],
        ], self::fixture('login-response.html'));
    }
}
