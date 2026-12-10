<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Tests\Unit;

use FourViewture\Docshots\Registry\RegistryFile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class RegistryFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/docshots-registry-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testOneFilePerContentTypeInRegistryOrder(): void
    {
        $path = $this->dir . '/registry.yaml';
        $registry = [
            'defaults' => ['strategy' => 'none'] + RegistryFile::defaultDefaults(),
            'contentTypes' => [
                'textmedia' => ['label' => 'Text & Media', 'variants' => []],
                'list:news_pi1' => ['label' => 'News', 'variants' => []],
                'header' => ['label' => 'Header', 'variants' => []],
            ],
        ];
        RegistryFile::save($path, $registry);

        self::assertFileExists($this->dir . '/content-elements/textmedia.yaml');
        self::assertFileExists($this->dir . '/content-elements/list-news_pi1.yaml');
        self::assertSame(['textmedia' => ['label' => 'Text & Media', 'variants' => []]], Yaml::parseFile($this->dir . '/content-elements/textmedia.yaml')['contentTypes']);
        $main = Yaml::parseFile($path);
        self::assertSame(['textmedia', 'list:news_pi1', 'header'], $main['order']);
        self::assertArrayNotHasKey('contentTypes', $main);

        $loaded = RegistryFile::load($path);
        self::assertSame(['textmedia', 'list:news_pi1', 'header'], array_keys($loaded['contentTypes']));
        self::assertSame('none', $loaded['defaults']['strategy']);

        // a vanished type loses its file
        unset($registry['contentTypes']['header']);
        RegistryFile::save($path, $registry);
        self::assertFileDoesNotExist($this->dir . '/content-elements/header.yaml');
    }

    public function testSingleFileOfTheOlderLayoutIsReadAndSplitOnSave(): void
    {
        mkdir($this->dir);
        $path = $this->dir . '/registry.yaml';
        file_put_contents($path, Yaml::dump(['defaults' => [], 'contentTypes' => ['b' => ['label' => 'B'], 'a' => ['label' => 'A']]], 10, 2));

        $loaded = RegistryFile::load($path);
        // no order list yet: alphabetical
        self::assertSame(['a', 'b'], array_keys($loaded['contentTypes']));

        RegistryFile::save($path, $loaded);
        self::assertArrayNotHasKey('contentTypes', Yaml::parseFile($path));
        self::assertSame(['a', 'b'], array_keys(RegistryFile::load($path)['contentTypes']));
    }
}
