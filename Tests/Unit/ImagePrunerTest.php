<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Tests\Unit;

use FourViewture\Docshots\Rst\ImagePruner;
use PHPUnit\Framework\TestCase;

final class ImagePrunerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/docshots-prune-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/ContentElements', 0777, true);
        file_put_contents($this->root . '/ContentElements/textmedia.rst', "..  docshot: textmedia__default.frontend\n    Dann erstelle einen Screenshot\n\n..  docshot: textmedia__default.backend\n");
        file_put_contents($this->root . '/Manual.rst', "..  image:: /Images/Screenshots/manual-shot/desktop-light-de.png\n");
        foreach (['textmedia__default.frontend', 'textmedia__default.backend-tab-1-sdef', 'textmedia__recursive-0.frontend', 'manual-shot'] as $id) {
            mkdir($this->root . '/Images/Screenshots/' . $id, 0777, true);
            touch($this->root . '/Images/Screenshots/' . $id . '/desktop-light-de.png');
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testOnlyFoldersWithoutBlockOrReferenceAreObsolete(): void
    {
        $pruner = new ImagePruner();
        $obsolete = $pruner->obsolete($this->root, $this->root . '/Images/Screenshots');
        self::assertSame([$this->root . '/Images/Screenshots/textmedia__recursive-0.frontend'], $obsolete);

        $pruner->remove($obsolete[0]);
        self::assertDirectoryDoesNotExist($obsolete[0]);
        self::assertDirectoryExists($this->root . '/Images/Screenshots/textmedia__default.backend-tab-1-sdef');
    }
}
