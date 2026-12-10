<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Registry;

use FourViewture\Docshots\Variant\VariantKey;

/**
 * Merges freshly discovered data into an existing registry entry
 * without losing anything that was added by hand.
 */
final class RegistryMerger
{
    public const GENERATED_TYPE_KEYS = ['type', 'ctype', 'listType', 'label', 'group', 'tabs', 'variableFields', 'status'];
    public const MANUAL_TYPE_KEYS = ['title', 'description', 'notes', 'skip', 'strategy', 'fields', 'sampleContent', 'backendTabs', 'frontend', 'selector', 'children', 'parent', 'urlParameters', 'page', 'maxHeight'];
    public const MANUAL_VARIANT_KEYS = ['title', 'description', 'notes', 'skip', 'sampleContent', 'backendTabs', 'frontend', 'selector', 'urlParameters', 'maxHeight', 'manual'];

    /** @var array{added: list<string>, obsolete: list<string>, reactivated: list<string>} */
    private array $report = ['added' => [], 'obsolete' => [], 'reactivated' => []];

    /**
     * @param array<string, mixed> $existing registry entry (may be empty)
     * @param array<string, mixed> $discovered generated keys from discovery
     * @param array<string, array{settings: array<string, string>, changedFields: list<string>}> $variants
     * @return array<string, mixed>
     */
    public function mergeType(string $typeKey, array $existing, array $discovered, array $variants): array
    {
        $isNew = $existing === [];
        $result = [];
        foreach (self::GENERATED_TYPE_KEYS as $key) {
            if ($key === 'status') {
                $result['status'] = 'active';
            } elseif (array_key_exists($key, $discovered)) {
                $result[$key] = $discovered[$key];
            }
        }
        $result['description'] = $existing['description'] ?? '';
        foreach (self::MANUAL_TYPE_KEYS as $key) {
            if (array_key_exists($key, $existing)) {
                $result[$key] = $existing[$key];
            }
        }
        if ($isNew) {
            $this->report['added'][] = $typeKey;
        } elseif (($existing['status'] ?? 'active') === 'obsolete') {
            $this->report['reactivated'][] = $typeKey;
        }

        $result['variants'] = $this->mergeVariants($typeKey, $existing['variants'] ?? [], $variants);
        return $result;
    }

    /**
     * @param array<string, mixed> $existing
     * @return array<string, mixed>
     */
    public function markTypeObsolete(string $typeKey, array $existing): array
    {
        if (($existing['status'] ?? 'active') !== 'obsolete') {
            $this->report['obsolete'][] = $typeKey;
        }
        $existing['status'] = 'obsolete';
        return $existing;
    }

    /**
     * @return array{added: list<string>, obsolete: list<string>, reactivated: list<string>}
     */
    public function getReport(): array
    {
        return $this->report;
    }

    /**
     * @param array<string, array<string, mixed>> $existing
     * @param array<string, array{settings: array<string, string>, changedFields: list<string>}> $generated
     * @return array<string, array<string, mixed>>
     */
    private function mergeVariants(string $typeKey, array $existing, array $generated): array
    {
        $result = [];
        foreach ($generated as $key => $variant) {
            $old = $existing[$key] ?? null;
            $merged = [
                'status' => 'active',
                'settings' => $variant['settings'],
                'changedFields' => $variant['changedFields'],
            ];
            foreach (self::MANUAL_VARIANT_KEYS as $manualKey) {
                if (is_array($old) && array_key_exists($manualKey, $old)) {
                    $merged[$manualKey] = $old[$manualKey];
                }
            }
            if ($old === null) {
                $this->report['added'][] = VariantKey::global($typeKey, (string)$key);
            }
            $result[(string)$key] = $merged;
        }

        foreach ($existing as $key => $old) {
            $key = (string)$key;
            if (isset($result[$key])) {
                continue;
            }
            if (($old['manual'] ?? false) === true) {
                $old['status'] ??= 'active';
                $old['changedFields'] = array_keys($old['settings'] ?? []);
                $result[$key] = $old;
                continue;
            }
            if (($old['status'] ?? 'active') !== 'obsolete') {
                $this->report['obsolete'][] = VariantKey::global($typeKey, $key);
            }
            $old['status'] = 'obsolete';
            $result[$key] = $old;
        }
        return $result;
    }
}
