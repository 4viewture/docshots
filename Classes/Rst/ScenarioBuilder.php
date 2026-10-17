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
            'screenshotNamed' => 'Dann erstelle einen Screenshot "%s"',
            'screenshot' => 'Dann erstelle einen Screenshot',
        ],
        'en' => [
            'openBackend' => 'Given I open the content element "%s" in the backend',
            'openFrontend' => 'Given I open the content element "%s" in the frontend',
            'clickTab' => 'When I click the tab "%s"',
            'screenshotNamed' => 'Then take a screenshot "%s"',
            'screenshot' => 'Then take a screenshot',
        ],
    ];

    /** @var array<string, string> */
    private array $steps;

    /**
     * @param string $language Gherkin language of the blocks (de, en) – must match the document language of the runner
     * @param list<string> $frontendTags e.g. ['@viewports:desktop', '@schemes:light']
     * @param list<string> $backendTags
     */
    public function __construct(
        private readonly string $language = 'en',
        private readonly array $frontendTags = ['@viewports:desktop', '@schemes:light'],
        private readonly array $backendTags = ['@viewports:desktop', '@schemes:light'],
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
            foreach ($screens as $screen) {
                $shot = 'tab-' . $screen['tab'] . ($screen['sheet'] !== null ? '-' . VariantKey::valueToken($screen['sheet']) : '');
                $steps[] = sprintf($this->steps['clickTab'], $this->stepArgument($screen['tabLabel']));
                if ($screen['sheetLabel'] !== null) {
                    $steps[] = sprintf($this->steps['clickTab'], $this->stepArgument($screen['sheetLabel']));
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
