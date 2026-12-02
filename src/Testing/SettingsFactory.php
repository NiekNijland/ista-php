<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Testing;

use NiekNijland\Ista\Data\Culture;
use NiekNijland\Ista\Data\Settings;

class SettingsFactory
{
    /**
     * @param  Culture[]|null  $availableCultures
     */
    public static function make(string $culture = 'nl-NL', ?array $availableCultures = null): Settings
    {
        return new Settings($culture, $availableCultures ?? [
            new Culture('nl-NL', 'Nederlands (Nederland) (nl-NL)'),
            new Culture('en-US', 'English (United States) (en-US)'),
        ]);
    }
}
