<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Tests\Unit\Support;

use NiekNijland\Ista\Support\BrowserHeaders;
use NiekNijland\Ista\Support\TransportRequest;
use PHPUnit\Framework\TestCase;

class BrowserHeadersTest extends TestCase
{
    public function test_typed_navigation_has_site_none_and_no_referer(): void
    {
        $headers = BrowserHeaders::for(TransportRequest::navigate('https://mijn.ista.nl/home/login', 'login page'));

        $this->assertSame('none', $headers['Sec-Fetch-Site']);
        $this->assertSame('navigate', $headers['Sec-Fetch-Mode']);
        $this->assertSame('document', $headers['Sec-Fetch-Dest']);
        $this->assertSame('?1', $headers['Sec-Fetch-User']);
        $this->assertSame('1', $headers['Upgrade-Insecure-Requests']);
        $this->assertArrayNotHasKey('Referer', $headers);
        $this->assertArrayNotHasKey('Origin', $headers);
        $this->assertSame(BrowserHeaders::USER_AGENT, $headers['User-Agent']);
    }

    public function test_form_submission_sets_origin_referer_and_fetch_site_by_origin(): void
    {
        $same = BrowserHeaders::for(TransportRequest::submitForm('https://login.ista.com/a', 's', [], 'https://login.ista.com/b'));
        $cross = BrowserHeaders::for(TransportRequest::submitForm('https://mijn.ista.nl/signin-oidc', 's', [], 'https://login.ista.com/b'));

        $this->assertSame('same-origin', $same['Sec-Fetch-Site']);
        $this->assertSame('cross-site', $cross['Sec-Fetch-Site']);
        $this->assertSame('https://login.ista.com', $cross['Origin']);
        $this->assertSame('https://login.ista.com/b', $cross['Referer']);
    }

    public function test_api_requests_carry_authorization_and_csrf_but_not_navigation_headers(): void
    {
        $post = BrowserHeaders::for(TransportRequest::api('https://mijn.ista.nl/api/x', 's', ['a' => 1], 'csrf-value'));
        $get = BrowserHeaders::for(TransportRequest::apiGet('https://mijn.ista.nl/api/Authorization/RefreshToken', 's'));

        $this->assertSame(BrowserHeaders::API_AUTHORIZATION, $post['Authorization']);
        $this->assertSame('csrf-value', $post['X-CSRF-TOKEN-ista-NL_TP']);
        $this->assertSame('application/json', $post['Content-Type']);
        $this->assertSame('cors', $post['Sec-Fetch-Mode']);
        $this->assertArrayNotHasKey('Upgrade-Insecure-Requests', $post);
        $this->assertArrayNotHasKey('X-CSRF-TOKEN-ista-NL_TP', $get);
        $this->assertSame(BrowserHeaders::API_AUTHORIZATION, $get['Authorization']);
    }

    public function test_overrides_replace_headers_case_insensitively(): void
    {
        $headers = BrowserHeaders::for(TransportRequest::navigate('https://mijn.ista.nl/', 's'), ['accept-language' => 'en', 'X-Extra' => '1']);

        $this->assertSame('en', $headers['accept-language']);
        $this->assertArrayNotHasKey('Accept-Language', $headers);
        $this->assertSame('1', $headers['X-Extra']);
    }
}
