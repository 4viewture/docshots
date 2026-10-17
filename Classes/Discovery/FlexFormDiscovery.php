<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Discovery;

use TYPO3\CMS\Core\Configuration\FlexForm\FlexFormTools;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Reads the FlexForm data structure of a content type and returns its sheets and
 * the fields with a finite set of values.
 *
 * Works for TYPO3 13 (ds array + ds_pointerField) and 14 (ds per type via columnsOverrides):
 * the raw TCA is passed as 5th argument, which v14 needs and v13 ignores.
 */
final class FlexFormDiscovery
{
    public function __construct(
        private readonly FieldAnalyzer $analyzer,
        private readonly LabelResolver $labels,
    ) {}

    /**
     * @param array<string, mixed> $fieldTca pi_flexform column TCA (columnsOverrides merged)
     * @param array<string, mixed> $row context row (CType, list_type)
     * @return array{sheets: list<array{name: string, label: string}>, fields: array<string, array<string, mixed>>}
     */
    public function discover(string $table, string $fieldName, array $fieldTca, array $row, int $pid): array
    {
        $dataStructure = $this->dataStructure($table, $fieldName, $fieldTca, $row);
        if ($dataStructure === []) {
            return ['sheets' => [], 'fields' => []];
        }

        $sheets = $dataStructure['sheets'] ?? ['sDEF' => $dataStructure];
        $resultSheets = [];
        $fields = [];
        foreach ($sheets as $sheetName => $sheet) {
            if (is_string($sheet)) {
                $sheet = $this->loadXml($sheet);
            }
            $root = $sheet['ROOT'] ?? [];
            $sheetLabel = $this->labels->resolve($root['sheetTitle'] ?? $root['TCEforms']['sheetTitle'] ?? '');
            $resultSheets[] = ['name' => (string)$sheetName, 'label' => $sheetLabel !== '' ? $sheetLabel : (string)$sheetName];

            foreach ($root['el'] ?? [] as $name => $element) {
                if (!is_array($element) || ($element['type'] ?? '') === 'array' || isset($element['section'])) {
                    continue;
                }
                $element = isset($element['TCEforms']) && is_array($element['TCEforms']) ? $element['TCEforms'] + $element : $element;
                $analysis = $this->analyzer->analyze($table, $fieldName, $element, [], $row, $pid);
                if ($analysis === null) {
                    continue;
                }
                $analysis['sheet'] = (string)$sheetName;
                $analysis['sheetLabel'] = $sheetLabel !== '' ? $sheetLabel : (string)$sheetName;
                $analysis['source'] = 'flexform';
                $fields[$fieldName . ':' . $sheetName . ':' . $name] = $analysis;
            }
        }
        return ['sheets' => $resultSheets, 'fields' => $fields];
    }

    private function dataStructure(string $table, string $fieldName, array $fieldTca, array $row): array
    {
        $tools = GeneralUtility::makeInstance(FlexFormTools::class);
        try {
            $identifier = $tools->getDataStructureIdentifier($fieldTca, $table, $fieldName, $row, $GLOBALS['TCA']);
            return $tools->parseDataStructureByIdentifier($identifier, $GLOBALS['TCA']);
        } catch (\Throwable) {
            // Fallback below: the column override of this type carries its own ds (v14)
            // or FlexFormTools could not resolve the identifier.
        }

        $ds = $fieldTca['config']['ds'] ?? null;
        if (is_array($ds)) {
            $ctype = (string)($row['CType'] ?? '');
            $listType = (string)($row['list_type'] ?? '');
            $ds = $ds[$listType . ',' . $ctype] ?? $ds['*,' . $ctype] ?? $ds[$listType . ',*'] ?? $ds[$listType] ?? $ds[$ctype] ?? $ds['default'] ?? null;
        }
        return is_string($ds) ? $this->loadXml($ds) : [];
    }

    private function loadXml(string $ds): array
    {
        if (str_starts_with($ds, 'FILE:')) {
            $ds = substr($ds, 5);
        }
        if (!str_starts_with(ltrim($ds), '<')) {
            $file = GeneralUtility::getFileAbsFileName($ds);
            $ds = $file !== '' && is_file($file) ? (string)file_get_contents($file) : '';
        }
        $array = $ds !== '' ? GeneralUtility::xml2array($ds) : [];
        return is_array($array) ? $array : [];
    }
}
