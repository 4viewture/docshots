<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Tests\Unit;

use FourViewture\Docshots\Discovery\ShowitemParser;
use PHPUnit\Framework\TestCase;

final class ShowitemParserTest extends TestCase
{
    public function testTabsAndPalettesAreResolved(): void
    {
        $tabs = ShowitemParser::parse(
            '--div--;General, --palette--;;general, header, bodytext;Text, --div--;Media, assets, --palette--;;mediaAdjustments, --div--;Access, hidden',
            [
                'general' => ['showitem' => 'CType;Type, colPos, --linebreak--, sys_language_uid'],
                'mediaAdjustments' => ['showitem' => 'imageorient, imagecols'],
            ]
        );

        self::assertCount(3, $tabs);
        self::assertSame('General', $tabs[0]['label']);
        self::assertSame(['CType', 'colPos', 'sys_language_uid', 'header', 'bodytext'], $tabs[0]['fields']);
        self::assertSame(['assets', 'imageorient', 'imagecols'], $tabs[1]['fields']);
        self::assertSame(['hidden'], $tabs[2]['fields']);
    }

    public function testShowitemWithoutLeadingDivGetsUnnamedFirstTab(): void
    {
        $tabs = ShowitemParser::parse('header, --div--;Extra, bodytext', []);
        self::assertSame('', $tabs[0]['label']);
        self::assertSame(['header'], $tabs[0]['fields']);
        self::assertSame('Extra', $tabs[1]['label']);
    }
}
