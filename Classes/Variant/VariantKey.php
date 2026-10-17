<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Variant;

/**
 * Deterministic, human-readable keys for content types and variants.
 *
 *   type key    textmedia, list:news_pi1
 *   type slug   textmedia, list-news_pi1           (file and folder names)
 *   variant     default, imageorient-25__imagecols-3
 *   global key  textmedia__imageorient-25           (tt_content.tx_docshots_key, Gherkin)
 */
final class VariantKey
{
    public const DEFAULT = 'default';
    private const MAX_LENGTH = 100;

    public static function typeSlug(string $typeKey): string
    {
        $slug = trim((string)preg_replace('/[^a-z0-9_]+/', '-', strtolower($typeKey)), '-');
        return $slug !== '' ? $slug : 'type';
    }

    public static function global(string $typeKey, string $variantKey): string
    {
        return self::typeSlug($typeKey) . '__' . $variantKey;
    }

    /**
     * @param array<string, string|int> $diff field key => value, only values differing from the base row
     */
    public static function forSettings(array $diff): string
    {
        if ($diff === []) {
            return self::DEFAULT;
        }
        $tokens = [];
        foreach ($diff as $field => $value) {
            $tokens[] = self::fieldToken((string)$field) . '-' . self::valueToken((string)$value);
        }
        $key = implode('__', $tokens);
        if (strlen($key) > self::MAX_LENGTH) {
            $key = rtrim(substr($key, 0, self::MAX_LENGTH - 10), '-_') . '__' . substr(md5($key), 0, 8);
        }
        return $key;
    }

    public static function fieldToken(string $fieldKey): string
    {
        if (str_starts_with($fieldKey, 'pi_flexform:')) {
            $name = (string)substr($fieldKey, (int)strrpos($fieldKey, ':') + 1);
            $name = (string)preg_replace('/^settings\./', '', $name);
        } else {
            $name = $fieldKey;
        }
        $token = trim((string)preg_replace('/[^a-z0-9_]+/', '-', strtolower($name)), '-');
        return $token !== '' ? $token : 'field';
    }

    public static function valueToken(string $value): string
    {
        if ($value === '') {
            return 'empty';
        }
        $token = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($value)), '-');
        return $token !== '' ? $token : substr(md5($value), 0, 6);
    }
}
