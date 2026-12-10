<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Rst;

use FourViewture\Docshots\Variant\VariantKey;

/**
 * Turns one registry variant into docshot blocks for the playwright-docshots runner
 * (npx docshots test). Shared by the RST and the .feature renderer.
 *
 * Every variant gets up to two blocks, each one scenario in the runner:
 *   <globalKey>.frontend   the rendered element (no backend session)
 *   <globalKey>.backend    the edit form, one named screenshot per tab ("tab-1", "tab-1-sdef")
 *
 * Only one sentence is TYPO3 specific ("ich öffne das Inhaltselement … im Backend"), it comes
 * from the bridge typo3.steps.ts and sets the element / edit form as active area. Clicking tabs
 * and taking screenshots use the built-in sentences of the runner.
 */
final class ScenarioBuilder
{
    private const STEPS = [
        'de' => [
            'openBackend' => 'Angenommen ich öffne das Inhaltselement "%s" im Backend',
            'openFrontend' => 'Angenommen ich öffne das Inhaltselement "%s" im Frontend',
            'clickTab' => 'Wenn ich auf den Tab "%s" klicke',
            'clickTabNth' => 'Wenn ich auf den %s Tab "%s" klicke',
            'first' => 'ersten',
            'last' => 'letzten',
            'screenshotNamed' => 'Dann erstelle einen Screenshot "%s"',
            'screenshot' => 'Dann erstelle einen Screenshot',
            'wholePage' => 'Und ich arbeite wieder auf der ganzen Seite',
            'pageTop' => 'Und ich scrolle an den Anfang der Seite',
        ],
        'en' => [
            'openBackend' => 'Given I open the content element "%s" in the backend',
            'openFrontend' => 'Given I open the content element "%s" in the frontend',
            'clickTab' => 'When I click the tab "%s"',
            'clickTabNth' => 'When I click the %s tab "%s"',
            'first' => 'first',
            'last' => 'last',
            'screenshotNamed' => 'Then take a screenshot "%s"',
            'screenshot' => 'Then take a screenshot',
            'wholePage' => 'And I work on the whole page again',
            'pageTop' => 'And I scroll to the top of the page',
        ],
    ];

    /** @var array<string, string> */
    private array $steps;

    /**
     * @param string $language Gherkin language of the blocks (de, en) – must match the document language of the runner
     * @param list<string> $frontendTags e.g. ['@viewports:desktop', '@schemes:light']
     * @param list<string> $backendTags
     * @param list<string> $overviewTags overview images of Index.rst – one fixed viewport, so all have the same size
     */
    public function __construct(
        private readonly string $language = 'en',
        private readonly array $frontendTags = ['@viewports:desktop', '@schemes:light'],
        private readonly array $backendTags = ['@viewports:desktop', '@schemes:light'],
        private readonly array $overviewTags = ['@viewports:desktop', '@schemes:light'],
    ) {
        $this->steps = self::STEPS[$language] ?? self::STEPS['en'];
    }

    public function language(): string
    {
        return isset(self::STEPS[$this->language]) ? $this->language : 'en';
    }

    /**
     * @param array<string, mixed> $type registry entry
     * @param array<string, mixed> $variant registry variant
     * @param array<string, mixed> $defaults registry defaults
     * @return array{
     *     globalKey: string,
     *     name: string,
     *     blocks: list<array{id: string, tags: list<string>, steps: list<string>}>,
     *     frontend: ?string,
     *     backend: list<array{id: string, tabLabel: string, sheetLabel: ?string}>
     * }
     *     frontend/backend[].id are the screenshot IDs ("<block id>" or "<block id>-<shot name>")
     */
    public function build(string $typeKey, string $variantKey, array $type, array $variant, array $defaults, string $title): array
    {
        $globalKey = VariantKey::global($typeKey, $variantKey);
        $blocks = [];
        $backend = [];

        $frontend = null;
        if (($variant['frontend'] ?? $type['frontend'] ?? true) !== false) {
            $frontend = $globalKey . '.frontend';
            $blocks[] = [
                'id' => $frontend,
                'tags' => $this->frontendTags,
                'steps' => [
                    sprintf($this->steps['openFrontend'], $globalKey),
                    $this->steps['screenshot'],
                ],
            ];
        }

        $screens = $this->screens($type, $variant, $variantKey, $defaults);
        if ($screens !== []) {
            $blockId = $globalKey . '.backend';
            $steps = [sprintf($this->steps['openBackend'], $globalKey)];
            $duplicates = $this->duplicateTabLabels($type);
            foreach ($screens as $screen) {
                $shot = 'tab-' . $screen['tab'] . ($screen['sheet'] !== null ? '-' . VariantKey::valueToken($screen['sheet']) : '');
                $steps[] = $this->clickTab($screen['tabLabel'], $duplicates, 'first');
                if ($screen['sheetLabel'] !== null) {
                    $steps[] = $this->clickTab($screen['sheetLabel'], $duplicates, 'last');
                }
                $steps[] = sprintf($this->steps['screenshotNamed'], $shot);
                $backend[] = ['id' => $blockId . '-' . $shot, 'tabLabel' => $screen['tabLabel'], 'sheetLabel' => $screen['sheetLabel']];
            }
            $blocks[] = ['id' => $blockId, 'tags' => $this->backendTags, 'steps' => $steps];
        }

        return [
            'globalKey' => $globalKey,
            'name' => ($type['label'] ?? $typeKey) . ' – ' . $title,
            'blocks' => $blocks,
            'frontend' => $frontend,
            'backend' => $backend,
        ];
    }

    /**
     * Overview image of a content type for Index.rst: the top of its docshot page – the default variant is the
     * first element there – captured as the visible screen (not cropped to the element), so all overview
     * images have the same size and show the element as a visitor sees the page.
     * Null for types without frontend output.
     *
     * @return array{id: string, tags: list<string>, steps: list<string>}|null
     */
    public function overview(string $typeKey, array $type, string $variantKey, array $variant): ?array
    {
        if (($variant['frontend'] ?? $type['frontend'] ?? true) === false) {
            return null;
        }
        return [
            'id' => VariantKey::typeSlug($typeKey) . '.overview',
            'tags' => $this->overviewTags,
            'steps' => [
                sprintf($this->steps['openFrontend'], VariantKey::global($typeKey, $variantKey)),
                $this->steps['wholePage'],
                $this->steps['pageTop'],
                $this->steps['screenshot'],
            ],
        ];
    }

    /**
     * Tab click; a label used for a main tab and a FlexForm sheet tab gets an ordinal:
     * main tabs come first in the form ("den ersten Tab"), sheet tabs later ("den letzten Tab").
     *
     * @param array<string, true> $duplicates
     */
    private function clickTab(string $label, array $duplicates, string $position): string
    {
        $label = $this->stepArgument($label);
        return isset($duplicates[$label])
            ? sprintf($this->steps['clickTabNth'], $this->steps[$position], $label)
            : sprintf($this->steps['clickTab'], $label);
    }

    /**
     * @return array<string, true> labels that are used for a main tab and a sheet tab of the type
     */
    private function duplicateTabLabels(array $type): array
    {
        $main = [];
        $sheets = [];
        foreach ($type['tabs'] ?? [] as $tab) {
            $main[$this->stepArgument((string)$tab['label'])] = true;
            foreach ($tab['sheets'] ?? [] as $sheet) {
                $sheets[$this->stepArgument((string)$sheet['label'])] = true;
            }
        }
        return array_intersect_key($main, $sheets);
    }

    /**
     * A quoted step argument must stay on one line and cannot contain double quotes.
     */
    private function stepArgument(string $value): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', str_replace('"', '', $value)));
    }

    /**
     * @return list<array{tab: int, tabLabel: string, sheet: ?string, sheetLabel: ?string}>
     */
    public function screens(array $type, array $variant, string $variantKey, array $defaults): array
    {
        $tabs = [];
        foreach ($type['tabs'] ?? [] as $tab) {
            $tabs[(int)$tab['index']] = $tab;
        }
        $mode = $variant['backendTabs'] ?? $type['backendTabs'] ?? $defaults['backendTabs'] ?? 'auto';
        if ($mode === 'auto' && ($variant['changedFields'] ?? []) === []) {
            $mode = 'all';
        }

        $screens = [];
        $addTab = function (array $tab, ?string $onlySheet = null) use (&$screens): void {
            $sheets = $tab['sheets'] ?? [];
            if (count($sheets) > 1) {
                foreach ($sheets as $sheet) {
                    if ($onlySheet === null || $onlySheet === $sheet['name']) {
                        $screens[$tab['index'] . ':' . $sheet['name']] = [
                            'tab' => (int)$tab['index'],
                            'tabLabel' => (string)$tab['label'],
                            'sheet' => (string)$sheet['name'],
                            'sheetLabel' => (string)$sheet['label'],
                        ];
                    }
                }
                return;
            }
            $screens[(string)$tab['index']] = [
                'tab' => (int)$tab['index'],
                'tabLabel' => (string)$tab['label'],
                'sheet' => null,
                'sheetLabel' => null,
            ];
        };

        if ($mode === 'none' || $mode === false) {
            return [];
        }
        if ($mode === 'all') {
            foreach ($tabs as $tab) {
                $addTab($tab);
            }
        } elseif ($mode === 'auto') {
            foreach ($variant['changedFields'] ?? [] as $field) {
                $spec = $type['variableFields'][$field] ?? null;
                if ($spec === null || !isset($tabs[(int)($spec['tab'] ?? -1)])) {
                    continue;
                }
                $addTab($tabs[(int)$spec['tab']], $spec['sheet'] ?? null);
            }
        } elseif (is_array($mode)) {
            foreach ($mode as $wanted) {
                foreach ($tabs as $tab) {
                    if ((is_int($wanted) && $tab['index'] === $wanted) || (string)$wanted === (string)$tab['label']) {
                        $addTab($tab);
                    }
                }
            }
        }
        return array_values($screens);
    }

    /**
     * Readable title: manual title, or "Field: Value · Field: Value".
     */
    public function title(array $type, array $variant, string $variantKey, string $defaultTitle): string
    {
        if (($variant['title'] ?? '') !== '') {
            return (string)$variant['title'];
        }
        if ($variantKey === VariantKey::DEFAULT || ($variant['settings'] ?? []) === []) {
            return $defaultTitle;
        }
        $parts = [];
        foreach ($variant['settings'] as $field => $value) {
            [$fieldLabel, $valueLabel] = $this->describe($type, (string)$field, (string)$value);
            $parts[] = $fieldLabel . ': ' . $valueLabel;
        }
        return implode(' · ', $parts);
    }

    /**
     * @return array{0: string, 1: string} field label, value label
     */
    public function describe(array $type, string $field, string $value): array
    {
        $spec = $type['variableFields'][$field] ?? [];
        $fieldLabel = (string)(($spec['label'] ?? '') !== '' ? $spec['label'] : $field);
        $valueLabel = '';
        foreach ($spec['values'] ?? [] as $candidate => $label) {
            if ((string)$candidate === $value) {
                $valueLabel = (string)$label;
            }
        }
        return [$fieldLabel, $valueLabel !== '' ? $valueLabel : $value];
    }
}
