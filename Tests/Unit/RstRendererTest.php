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

    public function testHiddenFieldsAreNeitherVariedNorListed(): void
    {
        $dispatcher = new class () implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                return $event;
            }
        };
        $defaults = ['hideFields' => ['imageorient']] + RegistryFile::defaultDefaults();
        $registry = (new Synchronizer(new VariantGenerator(), $dispatcher))->sync(
            ['defaults' => $defaults, 'contentTypes' => []],
            ['textmedia' => TextmediaDefinition::textmedia()]
        )['registry'];
        $type = $registry['contentTypes']['textmedia'];
        self::assertArrayNotHasKey('imageorient-25', $type['variants']);

        $rst = (new RstRenderer(new ScenarioBuilder('en'), 'en'))->renderType('textmedia', $type, $registry['defaults']);
        self::assertStringNotContainsString('Position and alignment', $rst);
        self::assertStringContainsString('   *  - Number of columns', $rst);
    }

    public function testTabLabelOfMainTabAndSheetGetsAnOrdinal(): void
    {
        $registry = $this->registry();
        $type = $registry['contentTypes']['news_list'];
        foreach ($type['tabs'] as $i => $tab) {
            foreach ($tab['sheets'] ?? [] as $j => $sheet) {
                $type['tabs'][$i]['sheets'][$j]['label'] = $type['tabs'][0]['label'];
            }
        }
        $rst = (new RstRenderer(new ScenarioBuilder('de'), 'de'))->renderType('news_list', $type, $registry['defaults']);
        $main = $type['tabs'][0]['label'];
        self::assertStringContainsString('Wenn ich auf den ersten Tab "' . $main . '" klicke', $rst);
        self::assertStringContainsString('Wenn ich auf den letzten Tab "' . $main . '" klicke', $rst);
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
        self::assertMatchesRegularExpression('/:hidden:\n   :titlesonly:\n\n   news_list\n   textmedia/', $index);
    }

    public function testIndexShowsCardsWithDefaultScreenshot(): void
    {
        $registry = $this->registry();
        $registry['contentTypes']['textmedia']['group'] = 'Standard';
        $registry['contentTypes']['news_list']['group'] = '';
        $index = (new RstRenderer(new ScenarioBuilder('de'), 'de'))->renderIndex($registry['contentTypes'], 'Übersicht', $registry['defaults']);

        self::assertStringContainsString("Übersicht\n=========", $index);
        // groups in registry order, elements without group last
        self::assertMatchesRegularExpression('/Standard\n=+\n.*Weitere\n=+\n/s', $index);
        self::assertStringContainsString(
            "    ..  card:: Text & Media\n\n"
            . "        ..  card-image:: /Images/Screenshots/textmedia.overview/desktop-light-de.png\n"
            . "            :alt: Text & Media\n"
            . "            :position: top\n\n"
            . "        Text mit Bildern.\n\n",
            $index
        );
        self::assertMatchesRegularExpression('/\n        \d+ Varianten · ``textmedia``\n/', $index);
        self::assertStringContainsString('..  card-footer:: :ref:`Einstellungen & Varianten <docshots-textmedia>`', $index);
    }

    public function testIndexTableWithoutImageForTypesWithoutFrontend(): void
    {
        $registry = $this->registry();
        $registry['contentTypes']['textmedia']['frontend'] = false;
        $index = (new RstRenderer(new ScenarioBuilder('en'), 'en'))->renderIndex($registry['contentTypes'], '', $registry['defaults'], 'table');

        self::assertStringContainsString('.. list-table::', $index);
        self::assertStringContainsString('   *  - :ref:`Text & Media <docshots-textmedia>`', $index);
        // no backend image as substitute – it would have another size than the overview images
        self::assertStringNotContainsString('textmedia__default.backend', $index);
        self::assertStringNotContainsString('..  docshot: textmedia.overview', $index);
        self::assertStringContainsString('      - .. image:: /Images/Screenshots/news_list.overview/desktop-light-en.png', $index);
        self::assertStringNotContainsString('card-grid', $index);
    }

    public function testOverviewImagesUseTheirOwnViewport(): void
    {
        $registry = $this->registry();
        $template = RstRenderer::withViewport('/Images/Screenshots/{id}/desktop-light-{lang}.webp', 'overview');
        self::assertSame('/Images/Screenshots/{id}/overview-light-{lang}.webp', $template);
        $scenarios = new ScenarioBuilder('de', [], [], ['@viewports:overview', '@schemes:light']);
        $index = (new RstRenderer($scenarios, 'de', '/Images/Screenshots/{id}/desktop-light-{lang}.webp', $template))
            ->renderIndex($registry['contentTypes'], '', $registry['defaults']);

        self::assertStringContainsString('..  card-image:: /Images/Screenshots/textmedia.overview/overview-light-de.webp', $index);
        self::assertStringContainsString("..  docshot: textmedia.overview\n    @viewports:overview @schemes:light\n", $index);
    }

    public function testIndexHasOverviewDocshotBlocksWithOneViewport(): void
    {
        $registry = $this->registry();
        $index = (new RstRenderer(new ScenarioBuilder('de'), 'de'))->renderIndex($registry['contentTypes'], '', $registry['defaults']);

        self::assertStringContainsString('..  docshot-language: de', $index);
        self::assertStringContainsString(
            "..  docshot: textmedia.overview\n"
            . "    @viewports:desktop @schemes:light\n"
            . "    Angenommen ich öffne das Inhaltselement \"textmedia__default\" im Frontend\n"
            . "    Und ich arbeite wieder auf der ganzen Seite\n"
            . "    Und ich scrolle an den Anfang der Seite\n"
            . "    Dann erstelle einen Screenshot\n",
            $index
        );
    }
}
