<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Registry;

use Symfony\Component\Yaml\Yaml;

/**
 * Reads and writes the registry YAML (content types, variants, manual descriptions).
 */
final class RegistryFile
{
    private const HEADER = <<<'TXT'
        # Docshot registry – maintained by "typo3 docshots:sync".
        #
        # Generated (overwritten on every sync): type, ctype, listType, label, group, tabs,
        #   variableFields, status and variants.*.settings / changedFields.
        # Manual (never touched by sync): description, notes, title, skip, strategy, fields,
        #   sampleContent, backendTabs, frontend – on content types and variants.
        # Variants with "manual: true" are kept as they are (own settings allowed).
        # Removed content types/variants get "status: obsolete" instead of being deleted.

        TXT;

    /**
     * @return array{defaults: array<string, mixed>, contentTypes: array<string, array<string, mixed>>}
     */
    public static function load(string $path): array
    {
        $data = is_file($path) ? (Yaml::parseFile($path) ?? []) : [];
        $data['defaults'] = array_replace(self::defaultDefaults(), $data['defaults'] ?? []);
        $data['contentTypes'] ??= [];
        return $data;
    }

    public static function save(string $path, array $data): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create directory ' . $dir, 1760620001);
        }
        $yaml = Yaml::dump(
            ['defaults' => $data['defaults'], 'contentTypes' => $data['contentTypes']],
            10,
            2,
            Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE
        );
        file_put_contents($path, self::HEADER . $yaml);
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaultDefaults(): array
    {
        return [
            'strategy' => 'single',
            'maxVariants' => 200,
            'backendTabs' => 'auto',
            'excludeFields' => [
                'CType', 'list_type', 'colPos', 'sys_language_uid', 'l18n_parent', 'l10n_parent',
                'hidden', 'starttime', 'endtime', 'fe_group', 'editlock', 'categories',
                'rowDescription', 'sectionIndex', 'linkToTop', 'date',
            ],
            'sampleContent' => [],
        ];
    }
}
