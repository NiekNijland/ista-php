<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Support;

use NiekNijland\Ista\Data\Culture;
use NiekNijland\Ista\Data\Profile;
use NiekNijland\Ista\Data\Settings;
use NiekNijland\Ista\Exception\IstaException;

/**
 * Reads the HTML fragments and pages of the portal that have no JSON API.
 */
class PortalPages
{
    public static function profile(string $html): Profile
    {
        $value = static fn (string $id): string => HtmlFormParser::inputByIdOrName($html, $id)['value'] ?? '';

        $given = HtmlFormParser::inputByIdOrName($html, 'GivenName');
        $username = HtmlFormParser::inputByIdOrName($html, 'UserName');

        if ($given === null && $username === null) {
            throw new IstaException('Profile fields not found in the response. The HTML structure of mijn.ista.nl may have changed.');
        }

        $mfa = HtmlFormParser::inputByIdOrName($html, 'SwitchMFA');

        return new Profile(
            givenName: $value('GivenName'),
            familyName: $value('FamilyName'),
            username: $value('UserName'),
            email: $value('umail'),
            phone: $value('utel'),
            previousVisit: $value('PreviousVisit'),
            accountLastChanged: $value('AccountLastChanged'),
            multiFactorEnabled: $mfa !== null && array_key_exists('checked', $mfa),
        );
    }

    public static function settings(string $html): Settings
    {
        $options = HtmlFormParser::selectOptions($html, 'selectedCulture');

        if ($options === []) {
            throw new IstaException('Culture selector not found in the response. The HTML structure of mijn.ista.nl may have changed.');
        }

        $selected = '';
        $cultures = [];

        foreach ($options as $option) {
            $cultures[] = new Culture($option['value'], $option['label']);

            if ($option['selected']) {
                $selected = $option['value'];
            }
        }

        return new Settings($selected, $cultures);
    }
}
