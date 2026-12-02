<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Data;

/**
 * Server-side settings of the portal: the display language (culture). Theme and the "explain consumption" toggle
 * live in the browser only and are not part of the API.
 */
readonly class Settings
{
    /**
     * @param  Culture[]  $availableCultures
     */
    public function __construct(
        public string $culture,
        public array $availableCultures = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        /** @var list<array<string, mixed>> $cultures */
        $cultures = $data['availableCultures'] ?? [];

        return new self(
            culture: (string) ($data['culture'] ?? ''),
            availableCultures: array_map(
                static fn (array $culture): Culture => Culture::fromArray($culture),
                $cultures,
            ),
        );
    }

    /**
     * @return array{culture: string, availableCultures: list<array{code: string, name: string}>}
     */
    public function toArray(): array
    {
        return [
            'culture' => $this->culture,
            'availableCultures' => array_values(array_map(
                static fn (Culture $culture): array => $culture->toArray(),
                $this->availableCultures,
            )),
        ];
    }
}
