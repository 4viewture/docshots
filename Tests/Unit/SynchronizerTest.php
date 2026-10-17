<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Tests\Unit;

use FourViewture\Docshots\Registry\RegistryFile;
use FourViewture\Docshots\Registry\Synchronizer;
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
        $registry['contentTypes']['textmedia']['variants']['my-combo'] = [
            'manual' => true,
            'settings' => ['imageorient' => '26', 'frame_class' => 'none'],
            'title' => 'Left without frame',
        ];

        $result = $sync->sync($registry, ['textmedia' => TextmediaDefinition::textmedia()]);
        $type = $result['registry']['contentTypes']['textmedia'];

        self::assertSame('Text with images.', $type['description']);
        self::assertSame('Image right of the text', $type['variants']['imageorient-25']['title']);
        self::assertFalse($type['variableFields']['layout']['varied']);
        self::assertFalse($type['variableFields']['imagecols']['varied']);
        // imagecols is fixed now -> its old variants become obsolete, manual one stays active
        self::assertSame('obsolete', $type['variants']['imagecols-3']['status']);
        self::assertSame('active', $type['variants']['my-combo']['status']);
        self::assertSame(['imageorient', 'frame_class'], $type['variants']['my-combo']['changedFields']);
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
