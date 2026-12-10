<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Registry;

use FourViewture\Docshots\Variant\VariantKey;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads and writes the registry: content types, variants, manual descriptions.
 *
 * Split into one file per content type, so reviews and merges stay small:
 *   registry.yaml                     defaults + order of the content types
 *   content-elements/<type slug>.yaml contentTypes: { <type key>: … }   (full structure, one type each)
 *
 * A single file with all "contentTypes" (older layout) is still read and split on the next save.
 */
final class RegistryFile
{
    public const TYPES_DIR = 'content-elements';

    private const HEADER = <<<'TXT'
        # Docshot registry – maintained by "typo3 docshots:sync".
        #
        # Generated (overwritten on every sync): type, ctype, listType, label, group, tabs,
        #   variableFields, status and variants.*.settings / changedFields.
        # defaults.excludeFields: never varied. defaults.hideFields / fields.hide: never varied and not
        #   listed in the settings table of the RST pages.
        # selector (defaults, type or variant): frontend element to screenshot, {uid} = element uid,
        #   e.g. '[data-twoclick-id="{uid}"]' or '#c{uid} + .stage' – default '#c{uid}'.
        # children (containers): [{colPos, CType, count, fields, children}] – default: one element per grid
        #   column, 3 items for nested containers.
        # urlParameters (type or variant): extra query parameters of the frontend URL, routed by the site,
        #   e.g. { tx_news_pi1: { action: detail, controller: News, news: 12 } }; {uid}, {pageUid} allowed.
        # Manual (never touched by sync): description, notes, title, skip, strategy, fields,
        #   sampleContent, backendTabs, frontend – on content types and variants.
        # Variants with "manual: true" are kept as they are (own settings allowed).
        # Removed content types/variants get "status: obsolete" instead of being deleted.

        TXT;

    private const TYPE_HEADER = <<<'TXT'
        # Docshot registry – one content type, maintained by "typo3 docshots:sync".
        # Generated and manual keys: see the header of registry.yaml.

        TXT;

    /**
     * @return array{defaults: array<string, mixed>, contentTypes: array<string, array<string, mixed>>}
     */
    public static function load(string $path): array
    {
        $data = is_file($path) ? (Yaml::parseFile($path) ?? []) : [];
        $types = (array)($data['contentTypes'] ?? []);
        foreach (glob(self::typesDir($path) . '/*.yaml') ?: [] as $file) {
            $types = array_replace($types, (array)((Yaml::parseFile($file) ?? [])['contentTypes'] ?? []));
        }

        // registry order first (page order, groups of the overview), unknown types alphabetically after it
        $ordered = [];
        foreach ((array)($data['order'] ?? []) as $typeKey) {
            if (isset($types[(string)$typeKey])) {
                $ordered[(string)$typeKey] = $types[(string)$typeKey];
            }
        }
        $rest = array_diff_key($types, $ordered);
        ksort($rest);

        return [
            'defaults' => array_replace(self::defaultDefaults(), (array)($data['defaults'] ?? [])),
            'contentTypes' => $ordered + $rest,
        ];
    }

    public static function save(string $path, array $data): void
    {
        $typesDir = self::typesDir($path);
        foreach ([dirname($path), $typesDir] as $dir) {
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException('Cannot create directory ' . $dir, 1760620001);
            }
        }
        $flags = Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE;
        $types = (array)($data['contentTypes'] ?? []);

        file_put_contents($path, self::HEADER . Yaml::dump(
            ['defaults' => $data['defaults'], 'order' => array_map('strval', array_keys($types))],
            10,
            2,
            $flags
        ));

        $written = [];
        foreach ($types as $typeKey => $type) {
            $file = $typesDir . '/' . VariantKey::typeSlug((string)$typeKey) . '.yaml';
            $content = self::TYPE_HEADER . Yaml::dump(['contentTypes' => [(string)$typeKey => $type]], 10, 2, $flags);
            // only write changed files – keeps timestamps and diffs quiet
            if (!is_file($file) || (string)file_get_contents($file) !== $content) {
                file_put_contents($file, $content);
            }
            $written[$file] = true;
        }
        foreach (glob($typesDir . '/*.yaml') ?: [] as $file) {
            if (!isset($written[$file])) {
                unlink($file);
            }
        }
    }

    public static function typesDir(string $path): string
    {
        return dirname($path) . '/' . self::TYPES_DIR;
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
            'hideFields' => ['hidden', 'editlock'],
            'sampleContent' => [],
        ];
    }
}
