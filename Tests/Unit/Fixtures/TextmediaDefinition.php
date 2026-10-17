<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Tests\Unit\Fixtures;

/**
 * Discovery output shaped like "textmedia" plus a FlexForm plugin, used by several tests.
 */
final class TextmediaDefinition
{
    public static function textmedia(): array
    {
        return [
            'type' => 'CType',
            'ctype' => 'textmedia',
            'listType' => null,
            'label' => 'Text & Media',
            'group' => 'Default',
            'tabs' => [
                ['index' => 0, 'label' => 'General', 'fields' => ['CType', 'header', 'bodytext']],
                ['index' => 1, 'label' => 'Media', 'fields' => ['assets', 'imageorient', 'imagecols']],
                ['index' => 2, 'label' => 'Appearance', 'fields' => ['layout', 'frame_class']],
            ],
            'variableFields' => [
                'imageorient' => [
                    'label' => 'Position and alignment',
                    'default' => '0',
                    'values' => ['0' => 'Above, center', '25' => 'In text, right', '26' => 'In text, left'],
                    'source' => 'tca',
                    'tab' => 1,
                ],
                'imagecols' => [
                    'label' => 'Number of columns',
                    'default' => '2',
                    'values' => ['1' => '1', '2' => '2', '3' => '3'],
                    'source' => 'tca',
                    'tab' => 1,
                ],
                'layout' => [
                    'label' => 'Layout',
                    'default' => '0',
                    'values' => ['0' => 'Default', '1' => 'Layout 1'],
                    'source' => 'tca',
                    'tab' => 2,
                    // only visible for frame "default"
                    'displayCond' => 'FIELD:frame_class:=:default',
                ],
                'frame_class' => [
                    'label' => 'Frame',
                    'default' => 'default',
                    'values' => ['default' => 'Default', 'none' => 'No frame'],
                    'source' => 'tca',
                    'tab' => 2,
                ],
            ],
        ];
    }

    public static function plugin(): array
    {
        return [
            'type' => 'CType',
            'ctype' => 'news_list',
            'listType' => null,
            'label' => 'News list',
            'group' => 'Plugins',
            'tabs' => [
                ['index' => 0, 'label' => 'General', 'fields' => ['header']],
                ['index' => 1, 'label' => 'Plugin', 'fields' => ['pi_flexform'], 'sheets' => [
                    ['name' => 'sDEF', 'label' => 'Settings'],
                    ['name' => 'additional', 'label' => 'Additional'],
                ]],
            ],
            'variableFields' => [
                'pi_flexform:sDEF:settings.orderBy' => [
                    'label' => 'Sort by',
                    'default' => 'datetime',
                    'values' => ['datetime' => 'Date', 'title' => 'Title'],
                    'source' => 'flexform',
                    'sheet' => 'sDEF',
                    'sheetLabel' => 'Settings',
                    'tab' => 1,
                ],
                'pi_flexform:additional:settings.hidePagination' => [
                    'label' => 'Hide pagination',
                    'default' => '0',
                    'values' => ['0' => 'No', '1' => 'Yes'],
                    'source' => 'flexform',
                    'sheet' => 'additional',
                    'sheetLabel' => 'Additional',
                    'tab' => 1,
                ],
            ],
        ];
    }
}
