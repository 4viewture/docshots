<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Variant;

use FourViewture\Docshots\Discovery\DisplayCondition;

/**
 * Builds the variants of one content type.
 *
 * Strategies:
 *  - none      only the default variant
 *  - single    default + every non-default value of every field on its own (best for docs)
 *  - pairwise  every value pair of two fields appears at least once (all-pairs, greedy)
 *  - full      the complete cartesian product (capped by $maxVariants)
 *
 * A field hidden by its displayCond is reset to the base value, so no variant
 * shows a setting an editor could not set. Variants that end up identical are merged.
 */
final class VariantGenerator
{
    public const STRATEGIES = ['none', 'single', 'pairwise', 'full'];

    /** @var array<string, array{displayCond?: mixed}> */
    private array $allFields = [];

    /**
     * @param array<string, array{default: string|int, values: list<string|int>, displayCond?: mixed}> $variedFields fields to vary, in display order
     * @param array<string, array{displayCond?: mixed}> $allFields all known fields (for displayCond checks)
     * @param array<string, string|int> $base complete base row (defaults + fixed values + CType/list_type)
     * @return array<string, array{settings: array<string, string>, changedFields: list<string>}> keyed by variant key, default first
     */
    public function generate(array $variedFields, array $allFields, array $base, string $strategy, int $maxVariants = 200): array
    {
        $this->allFields = $allFields;
        $base = array_map('strval', $base);
        foreach ($variedFields as $key => $spec) {
            $base[$key] ??= (string)$spec['default'];
        }

        $rows = match ($strategy) {
            'none' => [],
            'full' => $this->full($variedFields, $base, $maxVariants),
            'pairwise' => $this->pairwise($variedFields, $base, $maxVariants),
            default => $this->single($variedFields, $base),
        };
        array_unshift($rows, $base);

        $variants = [];
        foreach ($rows as $row) {
            $row = $this->normalize($row, $base);
            $diff = [];
            foreach (array_keys($variedFields) as $field) {
                if (($row[$field] ?? '') !== $base[$field]) {
                    $diff[$field] = $row[$field];
                }
            }
            $key = VariantKey::forSettings($diff);
            if (!isset($variants[$key])) {
                $variants[$key] = ['settings' => $diff, 'changedFields' => array_keys($diff)];
            }
            if (count($variants) >= $maxVariants) {
                break;
            }
        }
        return $variants;
    }

    /**
     * @return list<array<string, string>>
     */
    private function single(array $fields, array $base): array
    {
        $rows = [];
        foreach ($fields as $field => $spec) {
            foreach ($spec['values'] as $value) {
                $value = (string)$value;
                if ($value === $base[$field]) {
                    continue;
                }
                $rows[] = [$field => $value] + $base;
            }
        }
        return $rows;
    }

    /**
     * @return list<array<string, string>>
     */
    private function full(array $fields, array $base, int $max): array
    {
        $rows = [$base];
        foreach ($fields as $field => $spec) {
            $next = [];
            foreach ($rows as $row) {
                foreach ($spec['values'] as $value) {
                    $next[] = [$field => (string)$value] + $row;
                    if (count($next) >= $max * 4) {
                        break 2;
                    }
                }
            }
            $rows = $next;
        }
        return $rows;
    }

    /**
     * Greedy all-pairs generation.
     *
     * @return list<array<string, string>>
     */
    private function pairwise(array $fields, array $base, int $max): array
    {
        $keys = array_keys($fields);
        if (count($keys) < 2) {
            return $this->single($fields, $base);
        }
        $values = [];
        foreach ($keys as $i => $key) {
            $values[$i] = array_map('strval', $fields[$key]['values']);
        }

        $uncovered = [];
        $count = count($keys);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                foreach ($values[$i] as $a) {
                    foreach ($values[$j] as $b) {
                        $uncovered[self::pairId($i, $a, $j, $b)] = [$i, $a, $j, $b];
                    }
                }
            }
        }

        $rows = [];
        while ($uncovered !== [] && count($rows) < $max) {
            $seedId = array_key_first($uncovered);
            [$si, $sa, $sj, $sb] = $uncovered[$seedId];
            $chosen = [$si => $sa, $sj => $sb];

            for ($k = 0; $k < $count; $k++) {
                if (isset($chosen[$k])) {
                    continue;
                }
                $best = $values[$k][0];
                $bestScore = -1;
                foreach ($values[$k] as $candidate) {
                    $score = 0;
                    foreach ($chosen as $c => $cValue) {
                        $id = $c < $k ? self::pairId($c, $cValue, $k, $candidate) : self::pairId($k, $candidate, $c, $cValue);
                        if (isset($uncovered[$id])) {
                            $score++;
                        }
                    }
                    if ($score > $bestScore) {
                        $best = $candidate;
                        $bestScore = $score;
                    }
                }
                $chosen[$k] = $best;
            }

            $row = $base;
            foreach ($chosen as $k => $value) {
                $row[$keys[$k]] = $value;
            }
            $row = $this->normalize($row, $base);

            unset($uncovered[$seedId]);
            for ($i = 0; $i < $count; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    unset($uncovered[self::pairId($i, $row[$keys[$i]], $j, $row[$keys[$j]])]);
                }
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Resets fields whose displayCond is not met back to their base value.
     */
    private function normalize(array $row, array $base): array
    {
        for ($pass = 0; $pass < 3; $pass++) {
            $changed = false;
            foreach ($this->allFields as $field => $spec) {
                if (!isset($spec['displayCond'], $row[$field]) || $row[$field] === ($base[$field] ?? null)) {
                    continue;
                }
                if (!DisplayCondition::evaluate($spec['displayCond'], $this->lookup($field, $row))) {
                    $row[$field] = $base[$field] ?? '';
                    $changed = true;
                }
            }
            if (!$changed) {
                break;
            }
        }
        return $row;
    }

    /**
     * Resolves field names used in displayCond relative to the field that carries it.
     * FlexForm fields may reference "sheet.field", "field" (same sheet) or "parentRec.field".
     */
    private function lookup(string $ownerField, array $row): callable
    {
        return static function (string $name) use ($ownerField, $row): ?string {
            if (str_starts_with($ownerField, 'pi_flexform:')) {
                if (str_starts_with($name, 'parentRec.')) {
                    return $row[substr($name, 10)] ?? null;
                }
                $sheet = explode(':', $ownerField)[1] ?? 'sDEF';
                if (isset($row['pi_flexform:' . $sheet . ':' . $name])) {
                    return $row['pi_flexform:' . $sheet . ':' . $name];
                }
                if (str_contains($name, '.')) {
                    [$otherSheet, $otherName] = explode('.', $name, 2);
                    if (isset($row['pi_flexform:' . $otherSheet . ':' . $otherName])) {
                        return $row['pi_flexform:' . $otherSheet . ':' . $otherName];
                    }
                }
            }
            return isset($row[$name]) ? (string)$row[$name] : null;
        };
    }

    private static function pairId(int $i, string $a, int $j, string $b): string
    {
        return $i . "\0" . $a . "\0" . $j . "\0" . $b;
    }
}
