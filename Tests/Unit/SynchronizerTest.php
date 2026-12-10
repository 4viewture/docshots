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

final class SynchronizerTest extends TestCase
{
    private function synchronizer(): Synchronizer
    {
        $dispatcher = new class () implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                return $event;
            }
        };
        return new Synchronizer(new VariantGenerator(), $dispatcher);
    }

    private function emptyRegistry(): array
    {
        return ['defaults' => RegistryFile::defaultDefaults(), 'contentTypes' => []];
    }

    public function testFirstSyncCreatesTypesAndVariants(): void
    {
        $result = $this->synchronizer()->sync($this->emptyRegistry(), ['textmedia' => TextmediaDefinition::textmedia()]);
        $type = $result['registry']['contentTypes']['textmedia'];

        self::assertSame('active', $type['status']);
        self::assertSame('', $type['description']);
        self::assertTrue($type['variableFields']['imageorient']['varied']);
        self::assertArrayHasKey('imageorient-25', $type['variants']);
        self::assertContains('textmedia', $result['report']['added']);
    }

    public function testManualDataSurvivesResync(): void
    {
        $sync = $this->synchronizer();
        $registry = $sync->sync($this->emptyRegistry(), ['textmedia' => TextmediaDefinition::textmedia()])['registry'];

        $registry['contentTypes']['textmedia']['description'] = 'Text with images.';
        $registry['contentTypes']['textmedia']['fields'] = ['exclude' => ['layout'], 'fixed' => ['imagecols' => '2']];
        $registry['contentTypes']['textmedia']['variants']['imageorient-25']['title'] = 'Image right of the text';
        $registry['contentTypes']['textmedia']['selector'] = '[data-ce="{uid}"]';
        $registry['contentTypes']['textmedia']['variants']['imageorient-25']['selector'] = '#c{uid} .ce-gallery';
        $registry['contentTypes']['textmedia']['variants']['my-combo'] = [
            'manual' => true,
            'settings' => ['imageorient' => '26', 'frame_class' => 'none'],
            'title' => 'Left without frame',
        ];

        $result = $sync->sync($registry, ['textmedia' => TextmediaDefinition::textmedia()]);
        $type = $result['registry']['contentTypes']['textmedia'];

        self::assertSame('Text with images.', $type['description']);
        self::assertSame('Image right of the text', $type['variants']['imageorient-25']['title']);
        self::assertSame('[data-ce="{uid}"]', $type['selector']);
        self::assertSame('#c{uid} .ce-gallery', $type['variants']['imageorient-25']['selector']);
        self::assertFalse($type['variableFields']['layout']['varied']);
        self::assertFalse($type['variableFields']['imagecols']['varied']);
        // imagecols is fixed now -> its old variants become obsolete, manual one stays active
        self::assertSame('obsolete', $type['variants']['imagecols-3']['status']);
        self::assertSame('active', $type['variants']['my-combo']['status']);
        self::assertSame(['imageorient', 'frame_class'], $type['variants']['my-combo']['changedFields']);
    }

    public function testSharedFieldsAreOnlyVariedOnTheirOwner(): void
    {
        $registry = $this->emptyRegistry();
        $registry['defaults']['sharedFields'] = ['imagecols' => 'news_list'];
        $result = $this->synchronizer()->sync($registry, [
            'textmedia' => TextmediaDefinition::textmedia(),
            'news_list' => TextmediaDefinition::plugin(),
        ])['registry'];

        $textmedia = $result['contentTypes']['textmedia'];
        self::assertSame([], array_filter(array_keys($textmedia['variants']), static fn (string $key): bool => str_starts_with($key, 'imagecols-')));
        self::assertFalse($textmedia['variableFields']['imagecols']['varied']);
        self::assertSame('news_list', $textmedia['variableFields']['imagecols']['sharedWith']);

        // the owner does not show the field itself, it gets the definition of textmedia
        $owner = $result['contentTypes']['news_list'];
        self::assertTrue($owner['variableFields']['imagecols']['varied']);
        self::assertArrayHasKey('imagecols-3', $owner['variants']);
        // the owner keeps its position
        self::assertSame(['textmedia', 'news_list'], array_keys($result['contentTypes']));

        $rst = (new RstRenderer(new ScenarioBuilder('de'), 'de'))->renderType('textmedia', $textmedia, $result['defaults']);
        self::assertStringContainsString('      - siehe :ref:`docshots-news_list`', $rst);
    }

    public function testFieldDefaultsChangeTheStartValueButKeepTheField(): void
    {
        $sync = $this->synchronizer();
        $registry = $sync->sync($this->emptyRegistry(), ['textmedia' => TextmediaDefinition::textmedia()])['registry'];
        $registry['contentTypes']['textmedia']['fields'] = ['defaults' => ['imagecols' => '3']];
        $type = $sync->sync($registry, ['textmedia' => TextmediaDefinition::textmedia()])['registry']['contentTypes']['textmedia'];

        self::assertSame('3', $type['variableFields']['imagecols']['default']);
        self::assertTrue($type['variableFields']['imagecols']['varied']);
        // the old default (2) is a variant now, the new one is not
        self::assertSame('active', $type['variants']['imagecols-2']['status']);
        self::assertSame('obsolete', $type['variants']['imagecols-3']['status']);
    }

    public function testVanishedTypeBecomesObsolete(): void
    {
        $sync = $this->synchronizer();
        $registry = $sync->sync($this->emptyRegistry(), [
            'textmedia' => TextmediaDefinition::textmedia(),
            'news_list' => TextmediaDefinition::plugin(),
        ])['registry'];
        $registry['contentTypes']['news_list']['description'] = 'kept';

        $result = $sync->sync($registry, ['textmedia' => TextmediaDefinition::textmedia()]);

        self::assertSame('obsolete', $result['registry']['contentTypes']['news_list']['status']);
        self::assertSame('kept', $result['registry']['contentTypes']['news_list']['description']);
        self::assertContains('news_list', $result['report']['obsolete']);
    }

    public function testRegistryRoundTripThroughYaml(): void
    {
        $result = $this->synchronizer()->sync($this->emptyRegistry(), ['textmedia' => TextmediaDefinition::textmedia()]);
        $file = sys_get_temp_dir() . '/docshots-registry-' . uniqid() . '.yaml';
        RegistryFile::save($file, $result['registry']);
        $loaded = RegistryFile::load($file);
        unlink($file);

        self::assertSame(
            array_keys($result['registry']['contentTypes']['textmedia']['variants']),
            array_map('strval', array_keys($loaded['contentTypes']['textmedia']['variants']))
        );
        // a second sync on the loaded file reports nothing new
        $again = $this->synchronizer()->sync($loaded, ['textmedia' => TextmediaDefinition::textmedia()]);
        self::assertSame([], $again['report']['added']);
        self::assertSame([], $again['report']['obsolete']);
    }
}
