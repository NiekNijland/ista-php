<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Testing;

use NiekNijland\Ista\Data\Profile;

class ProfileFactory
{
    public static function make(
        string $givenName = 'Jan',
        string $familyName = 'Jansen',
        string $username = 'jan.jansen',
        string $email = 'jan.jansen@example.invalid',
        string $phone = '0612345678',
        string $previousVisit = '01-01-2026 12:00',
        string $accountLastChanged = '01-01-2025 12:00',
        bool $multiFactorEnabled = false,
    ): Profile {
        return new Profile($givenName, $familyName, $username, $email, $phone, $previousVisit, $accountLastChanged, $multiFactorEnabled);
    }
}
