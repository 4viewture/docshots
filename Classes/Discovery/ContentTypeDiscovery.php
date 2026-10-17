<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Discovery;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Utility\ArrayUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Reads all content types (CType, and list_type plugins on TYPO3 13) from the TCA of tt_content
 * together with their backend tabs and their fields with a finite set of values.
 */
final class ContentTypeDiscovery
{
    private const TABLE = 'tt_content';

    public function __construct(
        private readonly LabelResolver $labels,
        private readonly FieldAnalyzer $analyzer,
        private readonly FlexFormDiscovery $flexForms,
    ) {}

    /**
     * Yields one content type at a time, so the caller never has to hold all definitions at once.
     *
     * @return \Generator<string, array<string, mixed>> type key => generated registry keys
     */
    public function discover(int $pid): \Generator
    {
        $tca = $GLOBALS['TCA'][self::TABLE] ?? [];
        $pageTs = $pid > 0 ? BackendUtility::getPagesTSconfig($pid) : [];
        $tceForm = $pageTs['TCEFORM.'][self::TABLE . '.'] ?? [];
        $tcaDefaults = $pageTs['TCAdefaults.'][self::TABLE . '.'] ?? [];

        $ctypeConfig = $tca['columns']['CType']['config'] ?? [];
        $groups = $ctypeConfig['itemGroups'] ?? [];
        foreach ($this->filteredItems($ctypeConfig['items'] ?? [], $tceForm['CType.'] ?? []) as $item) {
            $ctype = (string)$item['value'];
            if ($ctype === 'list' && isset($tca['columns']['list_type'])) {
                continue; // expanded per plugin below (TYPO3 13)
            }
            $definition = $this->buildDefinition($tca, $ctype, null, $item, $groups, $tceForm, $tcaDefaults, $pid);
            if ($definition !== null) {
                yield $ctype => $definition;
            }
        }

        if (isset($tca['columns']['list_type'])) {
            $listConfig = $tca['columns']['list_type']['config'] ?? [];
            foreach ($this->filteredItems($listConfig['items'] ?? [], $tceForm['list_type.'] ?? []) as $item) {
                $listType = (string)$item['value'];
                if ($listType === '') {
                    continue;
                }
                $definition = $this->buildDefinition($tca, 'list', $listType, $item, $listConfig['itemGroups'] ?? [], $tceForm, $tcaDefaults, $pid);
                if ($definition !== null) {
                    yield 'list:' . $listType => $definition;
                }
            }
        }
    }

    private function buildDefinition(array $tca, string $ctype, ?string $listType, array $item, array $groups, array $tceForm, array $tcaDefaults, int $pid): ?array
    {
        $typeConfig = $tca['types'][$ctype] ?? null;
        if (!is_array($typeConfig) || ($typeConfig['showitem'] ?? '') === '') {
            return null;
        }
        $overrides = $typeConfig['columnsOverrides'] ?? [];
        $tabs = ShowitemParser::parse((string)$typeConfig['showitem'], $tca['palettes'] ?? []);

        if ($listType !== null) {
            $exclude = GeneralUtility::trimExplode(',', (string)($typeConfig['subtypes_excludelist'][$listType] ?? $tca['types']['list']['subtypes_excludelist'][$listType] ?? ''), true);
            $add = GeneralUtility::trimExplode(',', (string)($typeConfig['subtypes_addlist'][$listType] ?? $tca['types']['list']['subtypes_addlist'][$listType] ?? ''), true);
            foreach ($tabs as $i => $tab) {
                $tabs[$i]['fields'] = array_values(array_diff($tab['fields'], $exclude));
                $position = array_search('list_type', $tabs[$i]['fields'], true);
                if ($position !== false && $add !== []) {
                    array_splice($tabs[$i]['fields'], $position + 1, 0, array_diff($add, $tabs[$i]['fields']));
                }
            }
        }

        $row = ['CType' => $ctype, 'list_type' => $listType ?? '', 'pid' => $pid];
        $variableFields = [];
        $resultTabs = [];
        $tabIndex = 0;
        foreach ($tabs as $tab) {
            $visibleFields = [];
            $sheets = [];
            foreach ($tab['fields'] as $field) {
                if (!isset($tca['columns'][$field])) {
                    continue;
                }
                $fieldTca = $tca['columns'][$field];
                if (isset($overrides[$field]) && is_array($overrides[$field])) {
                    ArrayUtility::mergeRecursiveWithOverrule($fieldTca, $overrides[$field]);
                }
                $fieldTs = $this->fieldTs($tceForm, $field, $ctype);
                if ((bool)($fieldTs['disabled'] ?? false)) {
                    continue;
                }
                $visibleFields[] = $field;

                if (($fieldTca['config']['type'] ?? '') === 'flex') {
                    $flex = $this->flexForms->discover(self::TABLE, $field, $fieldTca, $row, $pid);
                    $sheets = $flex['sheets'];
                    foreach ($flex['fields'] as $key => $spec) {
                        $variableFields[$key] = $spec + ['tab' => $tabIndex];
                        $variableFields[$key]['tab'] = $tabIndex;
                    }
                    continue;
                }

                $analysis = $this->analyzer->analyze(self::TABLE, $field, $fieldTca, $fieldTs, $row, $pid, $tcaDefaults[$field] ?? null);
                if ($analysis !== null) {
                    $variableFields[$field] = $analysis + ['source' => 'tca', 'tab' => $tabIndex];
                }
            }
            if ($visibleFields === []) {
                continue; // FormEngine does not render empty tabs
            }
            $label = $this->labels->resolve($tab['label']);
            $resultTabs[] = array_filter([
                'index' => $tabIndex,
                'label' => $label !== '' ? $label : $this->labels->resolve('LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:general'),
                'fields' => $visibleFields,
                'sheets' => count($sheets) > 1 ? $sheets : null,
            ], static fn ($value) => $value !== null);
            $tabIndex++;
        }

        $groupKey = (string)($item['group'] ?? '');
        $label = $this->labels->resolve($item['label'] ?? '');
        return [
            'type' => $listType === null ? 'CType' : 'list_type',
            'ctype' => $ctype,
            'listType' => $listType,
            'label' => $label !== '' ? $label : ($listType ?? $ctype),
            'group' => $groupKey !== '' ? $this->labels->resolve($groups[$groupKey] ?? $groupKey) : '',
            'tabs' => $resultTabs,
            'variableFields' => $variableFields,
        ];
    }

    /**
     * TCEFORM.tt_content.<field> with TCEFORM.tt_content.<field>.types.<ctype> merged on top.
     */
    private function fieldTs(array $tceForm, string $field, string $ctype): array
    {
        $fieldTs = $tceForm[$field . '.'] ?? [];
        $typeTs = $fieldTs['types.'][$ctype . '.'] ?? [];
        unset($fieldTs['types.']);
        if ($typeTs !== []) {
            ArrayUtility::mergeRecursiveWithOverrule($fieldTs, $typeTs);
        }
        return $fieldTs;
    }

    /**
     * @return list<array{value: string, label: string, group?: string}>
     */
    private function filteredItems(array $items, array $fieldTs): array
    {
        $remove = GeneralUtility::trimExplode(',', (string)($fieldTs['removeItems'] ?? ''), true);
        $keep = isset($fieldTs['keepItems']) ? GeneralUtility::trimExplode(',', (string)$fieldTs['keepItems'], true) : null;
        $result = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $value = $item['value'] ?? $item[1] ?? null;
            if ($value === null || $value === '--div--' || in_array((string)$value, $remove, true)) {
                continue;
            }
            if ($keep !== null && !in_array((string)$value, $keep, true)) {
                continue;
            }
            $result[] = [
                'value' => (string)$value,
                'label' => (string)($item['label'] ?? $item[0] ?? ''),
                'group' => (string)($item['group'] ?? $item[3] ?? ''),
            ];
        }
        return $result;
    }
}
