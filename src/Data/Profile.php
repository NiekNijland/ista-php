<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Data;

/**
 * Read-only account profile as shown in the "Profiel" dialog of the portal. The password is never exposed.
 */
readonly class Profile
{
    public function __construct(
        public string $givenName,
        public string $familyName,
        public string $username,
        public string $email,
        public string $phone,
        public string $previousVisit = '',
        public string $accountLastChanged = '',
        public bool $multiFactorEnabled = false,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            givenName: (string) ($data['givenName'] ?? ''),
            familyName: (string) ($data['familyName'] ?? ''),
            username: (string) ($data['username'] ?? ''),
            email: (string) ($data['email'] ?? ''),
            phone: (string) ($data['phone'] ?? ''),
            previousVisit: (string) ($data['previousVisit'] ?? ''),
            accountLastChanged: (string) ($data['accountLastChanged'] ?? ''),
            multiFactorEnabled: (bool) ($data['multiFactorEnabled'] ?? false),
        );
    }

    /**
     * @return array{givenName: string, familyName: string, username: string, email: string, phone: string, previousVisit: string, accountLastChanged: string, multiFactorEnabled: bool}
     */
    public function toArray(): array
    {
        return [
            'givenName' => $this->givenName,
            'familyName' => $this->familyName,
            'username' => $this->username,
            'email' => $this->email,
            'phone' => $this->phone,
            'previousVisit' => $this->previousVisit,
            'accountLastChanged' => $this->accountLastChanged,
            'multiFactorEnabled' => $this->multiFactorEnabled,
        ];
    }
}
