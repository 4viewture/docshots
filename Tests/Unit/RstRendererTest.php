<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Tests\Unit;

use FourViewture\Docshots\Registry\RegistryFile;
use FourViewture\Docshots\Registry\Synchronizer;
use FourViewture\Docshots\Rst\RstRenderer;
use FourViewture\Docshots\Rst\ScenarioBuilder;
use FourViewture\Docshots\Tests\Unit\Fixtures\TextmediaDefinition;
use FourViewture\Docshots\Variant\VariantGenerator;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

final class RstRendererTest extends TestCase
{
    private function registry(): array
    {
        $dispatcher = new class () implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                return $event;
            }
        };
        $registry = (new Synchronizer(new VariantGenerator(), $dispatcher))->sync(
            ['defaults' => RegistryFile::defaultDefaults(), 'contentTypes' => []],
            ['textmedia' => TextmediaDefinition::textmedia(), 'news_list' => TextmediaDefinition::plugin()]
        )['registry'];
        $registry['contentTypes']['textmedia']['description'] = 'Text mit Bildern.';
        $registry['contentTypes']['textmedia']['variants']['imageorient-25']['title'] = 'Bild rechts im Text';
        return $registry;
    }

    public function testTypePageContainsFiguresAndDocshotBlocks(): void
    {
        $registry = $this->registry();
        $rst = (new RstRenderer(new ScenarioBuilder('de'), 'de'))->renderType('textmedia', $registry['contentTypes']['textmedia'], $registry['defaults']);

        self::assertStringContainsString("Text & Media\n============", $rst);
        self::assertStringContainsString('Text mit Bildern.', $rst);
        self::assertStringContainsString("Bild rechts im Text\n-------------------", $rst);
        self::assertStringContainsString('..  docshot-language: de', $rst);
        self::assertStringContainsString(
            "..  docshot: textmedia__imageorient-25.frontend\n"
            . "    @viewports:desktop @schemes:light\n"
            . "    Angenommen ich öffne das Inhaltselement \"textmedia__imageorient-25\" im Frontend\n"
            . "    Dann erstelle einen Screenshot\n",
            $rst
        );
        // auto mode: only the tab of the changed field
        self::assertStringContainsString(
            "..  docshot: textmedia__imageorient-25.backend\n"
            . "    @viewports:desktop @schemes:light\n"
            . "    Angenommen ich öffne das Inhaltselement \"textmedia__imageorient-25\" im Backend\n"
            . "    Wenn ich auf den Tab \"Media\" klicke\n"
            . "    Dann erstelle einen Screenshot \"tab-1\"\n\n",
            $rst
        );
        self::assertStringContainsString('.. figure:: /Images/Screenshots/textmedia__imageorient-25.frontend/desktop-light-de.png', $rst);
        self::assertStringContainsString('.. figure:: /Images/Screenshots/textmedia__imageorient-25.backend-tab-1/desktop-light-de.png', $rst);
        self::assertStringNotContainsString('textmedia__imageorient-25.backend-tab-0', $rst);
        // default variant shows every tab
        self::assertStringContainsString('textmedia__default.backend-tab-0/', $rst);
        self::assertStringContainsString('textmedia__default.backend-tab-2/', $rst);
        self::assertStringNotContainsString('code-block:: gherkin', $rst);
    }

    public function testEnglishStepsAndImageTemplate(): void
    {
        $registry = $this->registry();
        $rst = (new RstRenderer(new ScenarioBuilder('en', [], ['@viewports:wide']), 'en', '/Shots/{id}-{lang}.png'))
            ->renderType('textmedia', $registry['contentTypes']['textmedia'], $registry['defaults']);

        self::assertStringContainsString("..  docshot: textmedia__default.frontend\n    Given I open the content element \"textmedia__default\" in the frontend\n    Then take a screenshot\n", $rst);
        self::assertStringContainsString("    @viewports:wide\n    Given I open the content element \"textmedia__default\" in the backend\n    When I click the tab \"General\"\n    Then take a screenshot \"tab-0\"", $rst);
        self::assertStringContainsString('.. figure:: /Shots/textmedia__default.backend-tab-0-en.png', $rst);
    }

    public function testFlexFormSheetsBecomeNestedTabs(): void
    {
        $registry = $this->registry();
        $rst = (new RstRenderer(new ScenarioBuilder('en'), 'en'))->renderType('news_list', $registry['contentTypes']['news_list'], $registry['defaults']);

        self::assertStringContainsString('news_list__orderby-title.backend-tab-1-sdef/', $rst);
        self::assertStringNotContainsString('news_list__orderby-title.backend-tab-1-additional', $rst);
        self::assertStringContainsString('When I click the tab "Settings"', $rst);
        self::assertStringContainsString('news_list__default.backend-tab-1-additional/', $rst);
    }

    public function testIndexListsTypesSortedByLabel(): void
    {
        $registry = $this->registry();
        $index = (new RstRenderer(new ScenarioBuilder(), 'de'))->renderIndex($registry['contentTypes']);
        self::assertMatchesRegularExpression('/news_list\n   textmedia/', $index);
    }
}
