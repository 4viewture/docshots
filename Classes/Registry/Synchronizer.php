<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Registry;

use FourViewture\Docshots\Event\ModifyVariantsEvent;
use FourViewture\Docshots\Variant\VariantGenerator;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Discovery result + existing registry -> new registry.
 */
final class Synchronizer
{
    public function __construct(
        private readonly VariantGenerator $generator,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {}

    /**
     * @param iterable<string, array<string, mixed>> $discovered consumed once, may be a generator
     * @param list<string>|null $onlyTypes
     * @param (callable(string $typeKey, string $label, ?int $variantCount): void)|null $onProgress
     *        called after each discovered type; $variantCount is null if the type was skipped
     * @return array{registry: array<string, mixed>, report: array<string, list<string>>, summary: list<array{0: string, 1: string, 2: int, 3: string}>}
     */
    public function sync(array $registry, iterable $discovered, ?array $onlyTypes = null, ?callable $onProgress = null): array
    {
        $merger = new RegistryMerger();
        $defaults = $registry['defaults'];
        $existingTypes = $registry['contentTypes'] ?? [];
        $newTypes = [];
        $seenTypes = [];
        $summary = [];

        // shared fields (defaults.sharedFields: field => owner type) are only varied on their owner type;
        // the owner is processed after the discovery, when the field definitions of all types are known
        $shared = array_map('strval', (array)($defaults['sharedFields'] ?? []));
        $owners = array_flip(array_values($shared));
        $sharedSpecs = [];
        $deferred = [];

        foreach ($discovered as $typeKey => $definition) {
            $typeKey = (string)$typeKey;
            $seenTypes[$typeKey] = true;
            foreach ($shared as $field => $owner) {
                if (!isset($sharedSpecs[$field]) && isset($definition['variableFields'][$field])) {
                    $sharedSpecs[$field] = $definition['variableFields'][$field];
                }
            }
            $existing = $existingTypes[$typeKey] ?? [];
            if ($onlyTypes !== null && !in_array($typeKey, $onlyTypes, true)) {
                if ($existing !== []) {
                    $newTypes[$typeKey] = $existing;
                }
                if ($onProgress !== null) {
                    $onProgress($typeKey, (string)$definition['label'], null);
                }
                continue;
            }
            if (isset($owners[$typeKey])) {
                $newTypes[$typeKey] = null; // keeps the position in the registry
                $deferred[$typeKey] = $definition;
                continue;
            }
            $this->syncType($typeKey, $definition, $existing, $defaults, $shared, $merger, $newTypes, $summary, $onProgress);
            unset($definition);
        }

        foreach ($deferred as $typeKey => $definition) {
            foreach ($shared as $field => $owner) {
                if ($owner === $typeKey && !isset($definition['variableFields'][$field]) && isset($sharedSpecs[$field])) {
                    // the owner does not show the field itself – document it there anyway
                    $definition['variableFields'][$field] = ['tab' => 0, 'source' => 'shared'] + $sharedSpecs[$field];
                }
            }
            $this->syncType($typeKey, $definition, $existingTypes[$typeKey] ?? [], $defaults, $shared, $merger, $newTypes, $summary, $onProgress);
        }

        foreach ($existingTypes as $typeKey => $existing) {
            $typeKey = (string)$typeKey;
            if (!isset($newTypes[$typeKey]) && !isset($seenTypes[$typeKey])) {
                $newTypes[$typeKey] = $merger->markTypeObsolete($typeKey, $existing);
            }
        }

        $registry['contentTypes'] = array_filter($newTypes, static fn ($type): bool => $type !== null);
        return ['registry' => $registry, 'report' => $merger->getReport(), 'summary' => $summary];
    }

    /**
     * @param array<string, string> $shared field => owner type
     */
    private function syncType(
        string $typeKey,
        array $definition,
        array $existing,
        array $defaults,
        array $shared,
        RegistryMerger $merger,
        array &$newTypes,
        array &$summary,
        ?callable $onProgress,
    ): void {
        $fieldConfig = (array)($existing['fields'] ?? []);
        $include = array_map('strval', (array)($fieldConfig['include'] ?? []));
        $exclude = array_map('strval', array_merge(
            (array)($defaults['excludeFields'] ?? []),
            (array)($defaults['hideFields'] ?? []),
            (array)($fieldConfig['exclude'] ?? []),
            (array)($fieldConfig['hide'] ?? [])
        ));
        $fixed = array_map('strval', (array)($fieldConfig['fixed'] ?? []));
        // other starting value of a field, it stays varied (e.g. a visible header instead of the TSconfig default "hidden")
        $startValues = array_map('strval', (array)($fieldConfig['defaults'] ?? []));

        $varied = [];
        $all = [];
        $base = ['CType' => (string)$definition['ctype'], 'list_type' => (string)($definition['listType'] ?? '')];
        foreach ($definition['variableFields'] as $field => $spec) {
            $field = (string)$field;
            $sharedWith = isset($shared[$field]) && $shared[$field] !== $typeKey ? $shared[$field] : null;
            $isVaried = $sharedWith === null
                && !in_array($field, $exclude, true)
                && ($include === [] || in_array($field, $include, true))
                && !array_key_exists($field, $fixed);
            $definition['variableFields'][$field]['varied'] = $isVaried;
            if ($sharedWith !== null) {
                $definition['variableFields'][$field]['sharedWith'] = $sharedWith;
            }
            if (isset($startValues[$field]) && isset($spec['values'][$startValues[$field]])) {
                $spec['default'] = $startValues[$field];
                $definition['variableFields'][$field]['default'] = $startValues[$field];
            }
            $all[$field] = $spec;
            $base[$field] = $fixed[$field] ?? (string)$spec['default'];
            if ($isVaried) {
                $varied[$field] = ['default' => $spec['default'], 'values' => array_map('strval', array_keys($spec['values'])), 'displayCond' => $spec['displayCond'] ?? null];
            }
        }

        $strategy = (string)($existing['strategy'] ?? $defaults['strategy'] ?? 'single');
        $variants = $this->generator->generate($varied, $all, $base, $strategy, (int)($defaults['maxVariants'] ?? 200));
        $variants = $this->eventDispatcher->dispatch(new ModifyVariantsEvent($typeKey, $definition, $variants))->getVariants();

        $newTypes[$typeKey] = $merger->mergeType($typeKey, $existing, $definition, $variants);
        $summary[] = [$typeKey, (string)$definition['label'], count($variants), $strategy];
        if ($onProgress !== null) {
            $onProgress($typeKey, (string)$definition['label'], count($variants));
        }
    }
}
