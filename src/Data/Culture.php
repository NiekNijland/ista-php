<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Data;

readonly class Culture
{
    public function __construct(
        public string $code,
        public string $name,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self((string) ($data['code'] ?? ''), (string) ($data['name'] ?? ''));
    }

    /**
     * @return array{code: string, name: string}
     */
    public function toArray(): array
    {
        return ['code' => $this->code, 'name' => $this->name];
    }
}
