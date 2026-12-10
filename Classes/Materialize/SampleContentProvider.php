<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Materialize;

/**
 * Sample content for the docshot elements.
 *
 * Merge order: built-in defaults < registry defaults.sampleContent < contentTypes.<type>.sampleContent
 *   < contentTypes.<type>.variants.<variant>.sampleContent (e.g. a single image instead of a gallery)
 * Structure: ['fields' => [...], 'files' => [field => [paths]], 'flexform' => [sheet => [field => value]],
 *             'inline' => [inline field => [[child field => value], …]]]
 * The placeholder {pid} in field values is replaced with the docshot root PID (useful for menus).
 * FAL fields without files here get a dummy file (FileFieldResolver), empty text fields
 * lorem ipsum (TextFieldResolver) – both in the Materializer.
 */
final class SampleContentProvider
{
    private const IMAGES = [
        'EXT:docshots/Resources/Public/Samples/docshot-landscape.jpg',
        'EXT:docshots/Resources/Public/Samples/docshot-portrait.jpg',
        'EXT:docshots/Resources/Public/Samples/docshot-square.jpg',
    ];

    private const TEXT = TextFieldResolver::RICH;

    /**
     * @return array{fields: array<string, mixed>, files: array<string, list<string>>, flexform: array<string, array<string, string>>, inline: array<string, list<array<string, mixed>>>}
     */
    public function forType(string $ctype, ?string $listType, array $registryDefaults, array $typeSample, int $rootPid, array $variantSample = []): array
    {
        $sample = $this->builtIn($ctype);
        foreach ([$registryDefaults, $typeSample, $variantSample] as $override) {
            $sample['fields'] = array_replace($sample['fields'], (array)($override['fields'] ?? []));
            $sample['files'] = array_replace($sample['files'], (array)($override['files'] ?? []));
            $sample['flexform'] = array_replace_recursive($sample['flexform'], (array)($override['flexform'] ?? []));
            $sample['inline'] = array_replace($sample['inline'], (array)($override['inline'] ?? []));
        }
        foreach (['fields', 'flexform', 'inline'] as $part) {
            array_walk_recursive($sample[$part], static function (&$value) use ($rootPid): void {
                if (is_string($value)) {
                    $value = str_replace('{pid}', (string)$rootPid, $value);
                }
            });
        }
        return $sample;
    }

    private function builtIn(string $ctype): array
    {
        $fields = [
            'header' => 'Lorem ipsum dolor sit amet',
            'subheader' => 'Consectetur adipiscing elit',
        ];
        $files = [];
        switch ($ctype) {
            case 'text':
            case 'textpic':
            case 'textmedia':
                $fields['bodytext'] = self::TEXT;
                if ($ctype === 'textpic') {
                    $files['image'] = [self::IMAGES[0], self::IMAGES[1]];
                } elseif ($ctype === 'textmedia') {
                    $files['assets'] = [self::IMAGES[0], self::IMAGES[1]];
                }
                break;
            case 'image':
                $files['image'] = self::IMAGES;
                break;
            case 'bullets':
                $fields['bodytext'] = "Lorem ipsum dolor sit amet\nConsectetur adipiscing elit\nSed do eiusmod tempor";
                break;
            case 'table':
                $fields['bodytext'] = "Spalte 1|Spalte 2|Spalte 3\nLorem|Ipsum|Dolor\nSit|Amet|Consectetur";
                $fields['table_delimiter'] = 124;
                break;
            case 'uploads':
                $files['media'] = [FileFieldResolver::PDF, FileFieldResolver::SVG, self::IMAGES[0]];
                break;
            case 'html':
                $fields['bodytext'] = '<div class="docshot-html">' . self::TEXT . '</div>';
                break;
            default:
                if (str_starts_with($ctype, 'menu_')) {
                    $fields['pages'] = '{pid}';
                }
        }
        return ['fields' => $fields, 'files' => $files, 'flexform' => [], 'inline' => []];
    }
}
