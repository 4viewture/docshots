<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Materialize;

use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Finds the FAL fields (TCA type "file" or inline sys_file_reference) a content type shows in the
 * backend and picks a dummy file for each one that has no sample files:
 *   image fields (only image/media extensions allowed)  → docshot.svg, else a sample JPG
 *   file fields (anything else)                         → docshot.pdf, else svg / jpg
 * Fields that allow none of the dummies (e.g. only mp4) stay empty.
 */
final class FileFieldResolver
{
    public const SVG = 'EXT:docshots/Resources/Public/Samples/docshot.svg';
    public const PDF = 'EXT:docshots/Resources/Public/Samples/docshot.pdf';
    public const JPG = 'EXT:docshots/Resources/Public/Samples/docshot-landscape.jpg';

    /**
     * @param list<array{fields?: list<string>}> $tabs registry tabs (only visible fields)
     * @param list<string> $filledFields fields that already have sample files
     * @return array<string, list<string>> field => dummy file paths
     */
    public function dummies(string $ctype, array $tabs, array $filledFields): array
    {
        $result = [];
        foreach (ColumnConfig::visibleFields($tabs) as $field) {
            if (in_array($field, $filledFields, true)) {
                continue;
            }
            $config = $this->fileConfig($ctype, $field);
            if ($config === null) {
                continue;
            }
            $file = $this->pick($config);
            if ($file !== null) {
                $result[$field] = array_fill(0, max(1, (int)($config['minitems'] ?? 1)), $file);
            }
        }
        return $result;
    }

    /**
     * Column config with columnsOverrides of the type, or null if the field is no FAL field.
     *
     * @return array<string, mixed>|null
     */
    private function fileConfig(string $ctype, string $field): ?array
    {
        $config = ColumnConfig::get($ctype, $field);
        if ($config === null) {
            return null;
        }
        $type = $config['type'] ?? '';
        $isFile = $type === 'file' || ($type === 'inline' && ($config['foreign_table'] ?? '') === 'sys_file_reference');
        return $isFile && (int)($config['maxitems'] ?? 1) !== 0 ? $config : null;
    }

    private function pick(array $config): ?string
    {
        $allowed = $this->extensions($config['allowed'] ?? $config['overrideChildTca']['columns']['uid_local']['config']['appearance']['elementBrowserAllowed'] ?? '');
        $disallowed = $this->extensions($config['disallowed'] ?? '');
        $accepts = static fn (string $extension): bool => ($allowed === [] || in_array($extension, $allowed, true)) && !in_array($extension, $disallowed, true);

        $imageTypes = $this->extensions('common-image-types,common-media-types');
        $isImageField = $allowed !== [] ? array_diff($allowed, $imageTypes) === [] : $this->configuresImages($config);
        $candidates = $isImageField ? ['svg' => self::SVG, 'jpg' => self::JPG] : ['pdf' => self::PDF, 'svg' => self::SVG, 'jpg' => self::JPG];
        foreach ($candidates as $extension => $file) {
            if ($accepts($extension)) {
                return $file;
            }
        }
        return null;
    }

    /**
     * Without "allowed": the field is meant for images if its reference TCA configures
     * the image type (FileType::IMAGE = 2) or crop variants.
     */
    private function configuresImages(array $config): bool
    {
        $child = $config['overrideChildTca'] ?? [];
        return isset($child['types'][2]) || isset($child['columns']['crop']['config']['cropVariants']);
    }

    /**
     * "common-image-types,pdf" → ['gif', 'jpg', …, 'pdf']; empty or "*" → [] (= everything)
     *
     * @return list<string>
     */
    private function extensions(mixed $list): array
    {
        $result = [];
        foreach (GeneralUtility::trimExplode(',', strtolower((string)(is_array($list) ? implode(',', $list) : $list)), true) as $item) {
            $result = array_merge($result, match ($item) {
                '*' => [],
                'common-image-types' => GeneralUtility::trimExplode(',', strtolower((string)($GLOBALS['TYPO3_CONF_VARS']['GFX']['imagefile_ext'] ?? '')), true),
                'common-text-types' => GeneralUtility::trimExplode(',', strtolower((string)($GLOBALS['TYPO3_CONF_VARS']['SYS']['textfile_ext'] ?? '')), true),
                'common-media-types' => GeneralUtility::trimExplode(',', strtolower(($GLOBALS['TYPO3_CONF_VARS']['GFX']['imagefile_ext'] ?? '') . ',' . ($GLOBALS['TYPO3_CONF_VARS']['SYS']['mediafile_ext'] ?? '')), true),
                default => [$item],
            });
        }
        return array_values(array_unique($result));
    }
}
