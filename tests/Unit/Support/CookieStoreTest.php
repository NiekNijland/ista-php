<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Tests\Unit\Support;

use NiekNijland\Ista\Support\CookieStore;
use PHPUnit\Framework\TestCase;

class CookieStoreTest extends TestCase
{
    public function test_cookies_are_scoped_to_their_host(): void
    {
        $store = new CookieStore;
        $store->capture('https://a.example.invalid/x', ['one=1; Path=/'], 0.0);

        $this->assertSame('one=1', $store->headerFor('https://a.example.invalid/y'));
        $this->assertNull($store->headerFor('https://b.example.invalid/y'));
    }

    public function test_path_attribute_limits_where_the_cookie_is_sent(): void
    {
        $store = new CookieStore;
        $store->capture('https://a.example.invalid/', ['cb=1; path=/signin-oidc; secure', 'root=2; Path=/'], 0.0);

        $this->assertSame('cb=1; root=2', $store->headerFor('https://a.example.invalid/signin-oidc'));
        $this->assertSame('root=2', $store->headerFor('https://a.example.invalid/signin-oidc-other'));
        $this->assertSame('root=2', $store->headerFor('https://a.example.invalid/home'));
    }

    public function test_empty_value_max_age_zero_and_past_expiry_delete_the_cookie(): void
    {
        $store = new CookieStore;
        $store->capture('https://a.example.invalid/', ['a=1', 'b=2', 'c=3'], 100.0);
        $store->capture('https://a.example.invalid/', ['a=', 'b=2; Max-Age=0', 'c=3; Expires=Thu, 01 Jan 1970 00:00:00 GMT'], 100.0);

        $this->assertNull($store->headerFor('https://a.example.invalid/'));
        $this->assertTrue($store->isEmpty() || $store->toArray()['a.example.invalid'] === []);
    }

    public function test_values_may_contain_equals_signs_and_later_cookies_replace_earlier_ones(): void
    {
        $store = new CookieStore;
        $store->capture('https://a.example.invalid/', ['t=abc==; Path=/'], 0.0);
        $store->capture('https://a.example.invalid/', ['t=def==; Path=/'], 0.0);

        $this->assertSame('t=def==', $store->headerFor('https://a.example.invalid/'));
    }

    public function test_clear_and_replace(): void
    {
        $store = new CookieStore;
        $store->capture('https://a.example.invalid/', ['a=1'], 0.0);
        $exported = $store->toArray();

        $store->clear();
        $this->assertNull($store->headerFor('https://a.example.invalid/'));

        $store->replaceWith($exported);
        $this->assertSame('a=1', $store->headerFor('https://a.example.invalid/'));
    }

    public function test_cookies_without_name_or_url_without_host_are_ignored(): void
    {
        $store = new CookieStore;
        $store->capture('https://a.example.invalid/', ['=novalue', '  '], 0.0);
        $store->capture('not-a-url', ['a=1'], 0.0);

        $this->assertTrue($store->isEmpty());
    }
}
