<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Materialize;

use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Lorem ipsum for the text fields a content type shows in the backend, so custom elements
 * (quote, author, teaser texts, buttons …) render something meaningful:
 *
 *   input            title-like names (header, title, name …) → short text, others → a sentence; respects "max"
 *   text             rich text → two HTML paragraphs, plain → two sentences
 *   email / link     info@example.org / https://example.org
 *
 * Skipped: read-only fields, numbers, dates, colors, passwords, slugs, code editors and
 * fields with numeric/date "eval". Sample content of the registry always wins.
 */
final class TextFieldResolver
{
    public const SHORT = 'Lorem ipsum dolor';
    public const SENTENCE = 'Lorem ipsum dolor sit amet, consectetur adipiscing elit.';
    public const PLAIN = "Lorem ipsum dolor sit amet, consectetur adipiscing elit. Sed do eiusmod tempor incididunt ut labore et dolore magna aliqua.\n"
        . 'Ut enim ad minim veniam, quis nostrud exercitation ullamco laboris nisi ut aliquip ex ea commodo consequat.';
    public const RICH = '<p>Lorem ipsum dolor sit amet, <strong>consectetur adipiscing</strong> elit. '
        . 'Sed do eiusmod tempor incididunt ut labore et dolore magna aliqua. '
        . 'Ut enim ad minim veniam, quis nostrud <a href="https://example.org">exercitation ullamco</a> laboris.</p>'
        . '<p>Duis aute irure dolor in reprehenderit in voluptate velit esse cillum dolore eu fugiat nulla pariatur.</p>';
    public const EMAIL = 'info@example.org';
    public const URL = 'https://example.org';

    /** Fields that change the element in a way the docs do not want by default. */
    private const SKIP = ['header_link', 'rowDescription', 'tx_docshots_key', 'tx_docshots_hash'];
    private const SKIP_RENDER_TYPES = ['inputDateTime', 'colorpicker', 't3editor', 'codeEditor', 'belayoutwizard', 'inputLink'];
    private const SKIP_EVAL = ['int', 'num', 'double2', 'date', 'datetime', 'time', 'timesec', 'year', 'password', 'md5', 'saltedPassword'];
    private const TITLE_NAMES = '/(^|_)(header|headline|heading|title|name|label|caption|author|function|position|role)(_|$)/i';

    /**
     * @param list<array{fields?: list<string>}> $tabs registry tabs (only visible fields)
     * @param list<string> $filledFields fields that already have a value (sample content, variants, excluded fields)
     * @return array<string, string> field => value
     */
    public function defaults(string $ctype, array $tabs, array $filledFields): array
    {
        $result = [];
        foreach (ColumnConfig::visibleFields($tabs) as $field) {
            if (in_array($field, $filledFields, true) || in_array($field, self::SKIP, true)) {
                continue;
            }
            $config = ColumnConfig::get($ctype, $field);
            $value = $config !== null ? $this->valueFor($field, $config) : null;
            if ($value !== null) {
                $result[$field] = $value;
            }
        }
        return $result;
    }

    private function valueFor(string $field, array $config): ?string
    {
        if (($config['readOnly'] ?? false) || in_array($config['renderType'] ?? '', self::SKIP_RENDER_TYPES, true)) {
            return null;
        }
        $eval = GeneralUtility::trimExplode(',', (string)($config['eval'] ?? ''), true);
        if (array_intersect($eval, self::SKIP_EVAL) !== []) {
            return null;
        }
        $value = match ($config['type'] ?? '') {
            'input' => preg_match(self::TITLE_NAMES, $field) ? self::SHORT : self::SENTENCE,
            'text' => ($config['enableRichtext'] ?? false) ? self::RICH : self::PLAIN,
            'email' => self::EMAIL,
            'link' => self::URL,
            default => null,
        };
        if ($value === null) {
            return null;
        }
        $max = (int)($config['max'] ?? 0);
        return $max > 0 && mb_strlen($value) > $max ? $this->shorten($value, $max) : $value;
    }

    private function shorten(string $value, int $max): string
    {
        $cut = mb_substr($value, 0, $max);
        $space = mb_strrpos($cut, ' ');
        return rtrim($space !== false && $space > 0 ? mb_substr($cut, 0, $space) : $cut, ' ,.');
    }
}
