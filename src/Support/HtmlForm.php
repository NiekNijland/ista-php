<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Support;

readonly class HtmlForm
{
    /**
     * @param  array<string, string>  $attributes  Lower-cased attribute names of the form tag, values entity-decoded.
     * @param  list<array<string, string>>  $inputs  Attributes of every input tag, same normalisation.
     */
    public function __construct(
        public array $attributes,
        public array $inputs,
    ) {}

    public function id(): ?string
    {
        return $this->attributes['id'] ?? null;
    }

    public function action(): ?string
    {
        $action = $this->attributes['action'] ?? '';

        return $action === '' ? null : $action;
    }

    public function hasInputNamed(string $name): bool
    {
        foreach ($this->inputs as $input) {
            if (($input['name'] ?? null) === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * Name/value pairs of the hidden inputs, in document order; a later input with the same name wins.
     *
     * @return array<string, string>
     */
    public function hiddenFields(): array
    {
        $fields = [];

        foreach ($this->inputs as $input) {
            if (strtolower($input['type'] ?? '') === 'hidden' && isset($input['name']) && $input['name'] !== '') {
                $fields[$input['name']] = $input['value'] ?? '';
            }
        }

        return $fields;
    }
}
