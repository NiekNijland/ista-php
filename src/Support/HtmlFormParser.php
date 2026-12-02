<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Support;

/**
 * Small tolerant HTML form reader: any attribute order, any quoting, any tag case, entity-decoded values,
 * comments ignored. Avoids a dependency on ext-dom.
 */
class HtmlFormParser
{
    private const string ATTRIBUTE_PATTERN = '/([^\s"\'<>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'<>`]+)))?/';

    /**
     * @return list<HtmlForm>
     */
    public static function forms(string $html): array
    {
        $html = (string) preg_replace('/<!--.*?-->/s', '', $html);

        if (preg_match_all('/<form\b([^>]*)>(.*?)<\/form\s*>/is', $html, $matches, PREG_SET_ORDER) === 0) {
            return [];
        }

        $forms = [];

        foreach ($matches as $match) {
            $forms[] = new HtmlForm(self::attributes($match[1]), self::inputs($match[2]));
        }

        return $forms;
    }

    /**
     * Attributes of the first input tag in the document that has the given id or name, wherever it sits.
     *
     * @return array<string, string>|null
     */
    public static function inputByIdOrName(string $html, string $idOrName): ?array
    {
        $html = (string) preg_replace('/<!--.*?-->/s', '', $html);

        foreach (self::inputs($html) as $input) {
            if (($input['id'] ?? null) === $idOrName || ($input['name'] ?? null) === $idOrName) {
                return $input;
            }
        }

        return null;
    }

    /**
     * Content of the first <meta name="..."> tag with the given name.
     */
    public static function metaContent(string $html, string $name): ?string
    {
        $html = (string) preg_replace('/<!--.*?-->/s', '', $html);

        if (preg_match_all('/<meta\b([^>]*)>/i', $html, $matches) === 0) {
            return null;
        }

        foreach ($matches[1] as $tagBody) {
            $attributes = self::attributes($tagBody);

            if (($attributes['name'] ?? null) === $name && isset($attributes['content'])) {
                return $attributes['content'];
            }
        }

        return null;
    }

    /**
     * Options of the <select> with the given id or name, as value, label and selected flag.
     *
     * @return list<array{value: string, label: string, selected: bool}>
     */
    public static function selectOptions(string $html, string $idOrName): array
    {
        $html = (string) preg_replace('/<!--.*?-->/s', '', $html);

        if (preg_match_all('/<select\b([^>]*)>(.*?)<\/select\s*>/is', $html, $selects, PREG_SET_ORDER) === 0) {
            return [];
        }

        foreach ($selects as $select) {
            $attributes = self::attributes($select[1]);

            if (($attributes['id'] ?? null) !== $idOrName && ($attributes['name'] ?? null) !== $idOrName) {
                continue;
            }

            preg_match_all('/<option\b([^>]*)>(.*?)(?:<\/option\s*>|(?=<option\b)|$)/is', $select[2], $options, PREG_SET_ORDER);

            return array_map(static function (array $option): array {
                $optionAttributes = self::attributes($option[1]);
                $label = trim(html_entity_decode(strip_tags($option[2]), ENT_QUOTES | ENT_HTML5));

                return [
                    'value' => $optionAttributes['value'] ?? $label,
                    'label' => $label,
                    'selected' => array_key_exists('selected', $optionAttributes),
                ];
            }, $options);
        }

        return [];
    }

    /**
     * @return list<array<string, string>>
     */
    private static function inputs(string $html): array
    {
        if (preg_match_all('/<input\b([^>]*)>/i', $html, $matches) === 0) {
            return [];
        }

        return array_map(self::attributes(...), $matches[1]);
    }

    /**
     * @return array<string, string>
     */
    private static function attributes(string $tagBody): array
    {
        if (preg_match_all(self::ATTRIBUTE_PATTERN, $tagBody, $matches, PREG_SET_ORDER) === 0) {
            return [];
        }

        $attributes = [];

        foreach ($matches as $match) {
            $name = strtolower($match[1]);

            if (isset($attributes[$name])) {
                continue;
            }

            $value = ($match[2] ?? '') !== '' ? $match[2] : (($match[3] ?? '') !== '' ? $match[3] : ($match[4] ?? ''));
            $attributes[$name] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5);
        }

        return $attributes;
    }
}
