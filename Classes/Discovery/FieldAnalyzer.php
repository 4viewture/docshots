<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Discovery;

use TYPO3\CMS\Core\DataHandling\ItemProcessingService;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Decides whether a TCA/FlexForm field has a finite set of values worth turning into variants
 * and returns those values (labels resolved, TSconfig applied).
 */
final class FieldAnalyzer
{
    public function __construct(private readonly LabelResolver $labels) {}

    /**
     * @param array<string, mixed> $fieldTca column TCA (columnsOverrides already merged)
     * @param array<string, mixed> $fieldTs TCEFORM TSconfig for this field (type-specific part merged)
     * @param array<string, mixed> $row context row (CType, list_type, pid)
     * @return array{label: string, default: string, values: array<string, string>, displayCond?: mixed}|null
     */
    public function analyze(string $table, string $field, array $fieldTca, array $fieldTs, array $row, int $pid, mixed $tsDefault = null): ?array
    {
        $config = $fieldTca['config'] ?? [];
        $type = $config['type'] ?? '';
        if ((bool)($fieldTs['disabled'] ?? false) || ($config['readOnly'] ?? false)) {
            return null;
        }

        $values = match ($type) {
            'select' => $this->selectValues($table, $field, $config, $fieldTs, $row, $pid),
            'radio' => $this->itemValues($config['items'] ?? [], $fieldTs),
            'check' => $this->checkValues($config),
            default => null,
        };
        if ($values === null || count($values) < 2) {
            return null;
        }

        $default = $tsDefault ?? $config['default'] ?? array_key_first($values);
        if (!array_key_exists((string)$default, $values)) {
            $default = array_key_first($values);
        }

        $label = $this->labels->resolve($fieldTs['label'] ?? $fieldTca['label'] ?? '');
        $result = [
            'label' => $label !== '' ? $label : $field,
            'default' => (string)$default,
            'values' => $values,
        ];
        if (!empty($fieldTca['displayCond'])) {
            $result['displayCond'] = $fieldTca['displayCond'];
        }
        return $result;
    }

    /**
     * @return array<string, string>|null
     */
    private function selectValues(string $table, string $field, array $config, array $fieldTs, array $row, int $pid): ?array
    {
        $renderType = $config['renderType'] ?? 'selectSingle';
        if (!in_array($renderType, ['selectSingle', 'selectSingleBox'], true) && $renderType !== '') {
            return null;
        }
        if (!empty($config['foreign_table']) || (int)($config['maxitems'] ?? 1) > 1) {
            return null;
        }
        $items = $config['items'] ?? [];
        if (!empty($config['itemsProcFunc'])) {
            try {
                $items = GeneralUtility::makeInstance(ItemProcessingService::class)
                    ->getProcessingItems($table, $pid, $field, $row + ['pid' => $pid], $config, $items);
            } catch (\Throwable) {
                // keep the static items
            }
        }
        return $this->itemValues($items, $fieldTs);
    }

    /**
     * @return array<string, string>
     */
    private function itemValues(array $items, array $fieldTs): array
    {
        $values = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $value = $item['value'] ?? $item[1] ?? null;
            if ($value === null || $value === '--div--') {
                continue;
            }
            $values[(string)$value] = $this->labels->resolve($item['label'] ?? $item[0] ?? '');
        }

        foreach ((array)($fieldTs['addItems.'] ?? []) as $value => $label) {
            if (!is_array($label)) {
                $values[(string)$value] = $this->labels->resolve($label);
            }
        }
        if (isset($fieldTs['keepItems'])) {
            $keep = GeneralUtility::trimExplode(',', (string)$fieldTs['keepItems'], true);
            $values = array_filter($values, static fn ($key) => in_array((string)$key, $keep, true), ARRAY_FILTER_USE_KEY);
        }
        if (isset($fieldTs['removeItems'])) {
            foreach (GeneralUtility::trimExplode(',', (string)$fieldTs['removeItems'], true) as $remove) {
                unset($values[$remove]);
            }
        }
        foreach ((array)($fieldTs['altLabels.'] ?? []) as $value => $label) {
            if (!is_array($label) && isset($values[(string)$value])) {
                $values[(string)$value] = $this->labels->resolve($label);
            }
        }
        foreach ($values as $value => $label) {
            if ($label === '') {
                $values[$value] = (string)$value;
            }
        }
        return $values;
    }

    /**
     * Only single checkboxes (on/off); multi-item bitmask checkboxes are skipped.
     *
     * @return array<string, string>|null
     */
    private function checkValues(array $config): ?array
    {
        if (count($config['items'] ?? []) > 1) {
            return null;
        }
        return [
            '0' => $this->labels->resolve('LLL:EXT:core/Resources/Private/Language/locallang_common.xlf:no'),
            '1' => $this->labels->resolve('LLL:EXT:core/Resources/Private/Language/locallang_common.xlf:yes'),
        ];
    }
}
