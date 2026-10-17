<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Discovery;

/**
 * Splits a TCA "showitem" string into tabs with their field names (palettes resolved).
 */
final class ShowitemParser
{
    /**
     * @param array<string, array{showitem?: string}> $palettes
     * @return list<array{label: string, fields: list<string>}>
     */
    public static function parse(string $showitem, array $palettes): array
    {
        $tabs = [];
        $current = ['label' => '', 'fields' => []];

        foreach (self::split($showitem) as $item) {
            $parts = array_map('trim', explode(';', $item));
            $name = $parts[0];

            if ($name === '--div--') {
                if ($current['fields'] !== [] || $current['label'] !== '') {
                    $tabs[] = $current;
                }
                $current = ['label' => $parts[1] ?? '', 'fields' => []];
                continue;
            }

            if ($name === '--palette--') {
                $palette = $parts[2] ?? '';
                foreach (self::split($palettes[$palette]['showitem'] ?? '') as $paletteItem) {
                    $paletteField = trim(explode(';', $paletteItem)[0]);
                    if ($paletteField !== '' && !str_starts_with($paletteField, '--')) {
                        $current['fields'][] = $paletteField;
                    }
                }
                continue;
            }

            if ($name !== '' && !str_starts_with($name, '--')) {
                $current['fields'][] = $name;
            }
        }

        if ($current['fields'] !== [] || $current['label'] !== '') {
            $tabs[] = $current;
        }

        return $tabs;
    }

    /**
     * @return list<string>
     */
    private static function split(string $value): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', $value)),
            static fn (string $part): bool => $part !== ''
        ));
    }
}
