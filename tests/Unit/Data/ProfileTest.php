<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Tests\Unit\Data;

use NiekNijland\Ista\Data\Culture;
use NiekNijland\Ista\Data\Profile;
use NiekNijland\Ista\Data\Settings;
use NiekNijland\Ista\Exception\IstaException;
use NiekNijland\Ista\Support\PortalPages;
use NiekNijland\Ista\Testing\ProfileFactory;
use NiekNijland\Ista\Testing\SettingsFactory;
use NiekNijland\Ista\Tests\LoginResponses;
use PHPUnit\Framework\TestCase;

class ProfileTest extends TestCase
{
    public function test_profile_round_trips_through_arrays(): void
    {
        $profile = ProfileFactory::make(multiFactorEnabled: true);

        $this->assertEquals($profile, Profile::fromArray($profile->toArray()));
        $this->assertSame('', Profile::fromArray([])->email);
    }

    public function test_settings_round_trip_through_arrays(): void
    {
        $settings = SettingsFactory::make();

        $this->assertEquals($settings, Settings::fromArray($settings->toArray()));
        $this->assertEquals(new Culture('nl-NL', 'Nederlands'), Culture::fromArray(['code' => 'nl-NL', 'name' => 'Nederlands']));
        $this->assertSame([], Settings::fromArray([])->availableCultures);
    }

    public function test_portal_pages_parse_the_fixtures(): void
    {
        $profile = PortalPages::profile(LoginResponses::fixture('profile.html'));
        $settings = PortalPages::settings(LoginResponses::fixture('settings.html'));

        $this->assertSame('Jan Jansen', $profile->givenName.' '.$profile->familyName);
        $this->assertSame('nl-NL', $settings->culture);
    }

    public function test_profile_without_mfa_switch_is_disabled(): void
    {
        $profile = PortalPages::profile('<input id="GivenName" value="A"><input id="SwitchMFA" type="checkbox">');

        $this->assertFalse($profile->multiFactorEnabled);
    }

    public function test_unrecognised_profile_page_throws(): void
    {
        $this->expectException(IstaException::class);
        $this->expectExceptionMessage('Profile fields not found');

        PortalPages::profile('<p>login</p>');
    }

    public function test_unrecognised_settings_page_throws(): void
    {
        $this->expectException(IstaException::class);
        $this->expectExceptionMessage('Culture selector not found');

        PortalPages::settings('<p>login</p>');
    }
}
