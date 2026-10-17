<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Materialize;

use TYPO3\CMS\Core\Utility\ArrayUtility;

/**
 * TCA config of a tt_content column as a content type sees it (columnsOverrides merged).
 */
final class ColumnConfig
{
    private const TABLE = 'tt_content';

    /**
     * @return array<string, mixed>|null
     */
    public static function get(string $ctype, string $field): ?array
    {
        $tca = $GLOBALS['TCA'][self::TABLE] ?? [];
        $config = $tca['columns'][$field]['config'] ?? null;
        if (!is_array($config)) {
            return null;
        }
        $override = $tca['types'][$ctype]['columnsOverrides'][$field]['config'] ?? null;
        if (is_array($override)) {
            ArrayUtility::mergeRecursiveWithOverrule($config, $override);
        }
        return $config;
    }

    /**
     * Visible fields of a type in display order, from the registry tabs.
     *
     * @param list<array{fields?: list<string>}> $tabs
     * @return list<string>
     */
    public static function visibleFields(array $tabs): array
    {
        $fields = [];
        foreach ($tabs as $tab) {
            foreach ($tab['fields'] ?? [] as $field) {
                $fields[(string)$field] = true;
            }
        }
        return array_keys($fields);
    }
}
