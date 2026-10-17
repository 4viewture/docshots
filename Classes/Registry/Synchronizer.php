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

        foreach ($discovered as $typeKey => $definition) {
            $typeKey = (string)$typeKey;
            $seenTypes[$typeKey] = true;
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

            $fieldConfig = (array)($existing['fields'] ?? []);
            $include = array_map('strval', (array)($fieldConfig['include'] ?? []));
            $exclude = array_merge(array_map('strval', (array)($defaults['excludeFields'] ?? [])), array_map('strval', (array)($fieldConfig['exclude'] ?? [])));
            $fixed = array_map('strval', (array)($fieldConfig['fixed'] ?? []));

            $varied = [];
            $all = [];
            $base = ['CType' => (string)$definition['ctype'], 'list_type' => (string)($definition['listType'] ?? '')];
            foreach ($definition['variableFields'] as $field => $spec) {
                $field = (string)$field;
                $isVaried = !in_array($field, $exclude, true)
                    && ($include === [] || in_array($field, $include, true))
                    && !array_key_exists($field, $fixed);
                $definition['variableFields'][$field]['varied'] = $isVaried;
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
            unset($definition, $variants);
        }

        foreach ($existingTypes as $typeKey => $existing) {
            $typeKey = (string)$typeKey;
            if (!isset($newTypes[$typeKey]) && !isset($seenTypes[$typeKey])) {
                $newTypes[$typeKey] = $merger->markTypeObsolete($typeKey, $existing);
            }
        }

        $registry['contentTypes'] = $newTypes;
        return ['registry' => $registry, 'report' => $merger->getReport(), 'summary' => $summary];
    }
}
