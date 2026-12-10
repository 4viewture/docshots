<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Materialize;

use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Child elements for container content elements (b13/container), so containers render like on a real page.
 *
 * Automatic plan, per grid column of the container:
 *   CType   first allowed CType of the column (that exists, "list" excluded), otherwise "textmedia"
 *   count   3 if the child is a container itself (accordion items, tabs …) or the container is a list
 *           (top level, only one column: sliders, shopping lists …), otherwise 1
 * Children that are containers get children too, up to MAX_DEPTH levels.
 *
 * Override per type in the registry (manual key "children", nested lists allowed):
 *   children:
 *     - { colPos: 10000, CType: container_ce_accordion_element, count: 4, fields: { header: 'Frage' }, children: [...] }
 */
final class ContainerChildren
{
    public const MAX_DEPTH = 3;
    private const FALLBACK_CTYPE = 'textmedia';
    /** never chosen automatically: "list" needs a concrete plugin (list_type), otherwise the page crashes */
    private const NOT_AUTOMATIC = ['list'];
    private const ITEM_COUNT = 3;

    /**
     * @param array<string, mixed> $type registry entry of the container (may be empty)
     * @return list<array{colPos: int, CType: string, count: int, fields: array<string, mixed>, children: list<array>}>
     */
    public function plan(string $ctype, array $type = [], int $depth = 0): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return [];
        }
        if (isset($type['children']) && is_array($type['children'])) {
            return $this->normalize($type['children'], $depth, $ctype);
        }
        $plan = [];
        $columns = $this->columns($ctype);
        $isList = $depth === 0 && count($columns) === 1;
        foreach ($columns as $column) {
            $child = $this->childCType($column, $ctype);
            if ($child === null) {
                continue;
            }
            $isContainer = $this->isContainer($child);
            $plan[] = [
                'colPos' => $column['colPos'],
                'CType' => $child,
                'count' => $isContainer || $isList ? self::ITEM_COUNT : 1,
                'fields' => [],
                'children' => $isContainer ? $this->plan($child, [], $depth + 1) : [],
            ];
        }
        return $plan;
    }

    /**
     * Container a content type is shown in, for types that only make sense inside one
     * (accordion item, tab item …): a container type that another container names explicitly as allowed
     * CType of a column. Normal content elements (textmedia …) are never wrapped automatically.
     * Registry override: "parent: { CType: …, colPos: … }" or "parent: false".
     *
     * @param array<string, mixed> $type registry entry
     * @return array{CType: string, colPos: int}|null
     */
    public function parentFor(string $ctype, array $type = []): ?array
    {
        if (array_key_exists('parent', $type)) {
            if (!is_array($type['parent']) || ($type['parent']['CType'] ?? '') === '') {
                return null;
            }
            $parent = (string)$type['parent']['CType'];
            return ['CType' => $parent, 'colPos' => (int)($type['parent']['colPos'] ?? $this->columns($parent)[0]['colPos'] ?? 0)];
        }
        if (!$this->isContainer($ctype)) {
            return null;
        }
        foreach (array_keys($GLOBALS['TCA']['tt_content']['containerConfiguration'] ?? []) as $container) {
            if ($container === $ctype) {
                continue;
            }
            foreach ($this->columns((string)$container) as $column) {
                if (in_array($ctype, $column['allowed'], true)) {
                    return ['CType' => (string)$container, 'colPos' => $column['colPos']];
                }
            }
        }
        return null;
    }

    public function isContainer(string $ctype): bool
    {
        return isset($GLOBALS['TCA']['tt_content']['containerConfiguration'][$ctype]);
    }

    /**
     * @return list<array{colPos: int, allowed: list<string>, disallowed: list<string>}>
     */
    private function columns(string $ctype): array
    {
        $columns = [];
        foreach ($GLOBALS['TCA']['tt_content']['containerConfiguration'][$ctype]['grid'] ?? [] as $row) {
            foreach ((array)$row as $column) {
                if (!isset($column['colPos'])) {
                    continue;
                }
                $columns[] = [
                    'colPos' => (int)$column['colPos'],
                    'allowed' => GeneralUtility::trimExplode(',', (string)($column['allowed']['CType'] ?? ''), true),
                    'disallowed' => GeneralUtility::trimExplode(',', (string)($column['disallowed']['CType'] ?? ''), true),
                ];
            }
        }
        return $columns;
    }

    private function childCType(array $column, string $parent): ?string
    {
        $types = $GLOBALS['TCA']['tt_content']['types'] ?? [];
        $candidates = $column['allowed'] !== [] ? $column['allowed'] : [self::FALLBACK_CTYPE];
        foreach ($candidates as $candidate) {
            if ($candidate !== $parent && isset($types[$candidate]) && !in_array($candidate, $column['disallowed'], true)
                && !in_array($candidate, self::NOT_AUTOMATIC, true)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * @return list<array{colPos: int, CType: string, count: int, fields: array<string, mixed>, children: list<array>}>
     */
    private function normalize(array $children, int $depth, string $parent): array
    {
        $firstColumn = $this->columns($parent)[0]['colPos'] ?? 0;
        $plan = [];
        foreach ($children as $child) {
            if (!is_array($child) || ($child['CType'] ?? '') === '') {
                continue;
            }
            $plan[] = [
                'colPos' => (int)($child['colPos'] ?? $firstColumn),
                'CType' => (string)$child['CType'],
                'count' => max(1, (int)($child['count'] ?? 1)),
                'fields' => (array)($child['fields'] ?? []),
                'children' => $depth + 1 < self::MAX_DEPTH && is_array($child['children'] ?? null)
                    ? $this->normalize($child['children'], $depth + 1, (string)$child['CType'])
                    : ($this->isContainer((string)$child['CType']) ? $this->plan((string)$child['CType'], [], $depth + 1) : []),
            ];
        }
        return $plan;
    }
}
