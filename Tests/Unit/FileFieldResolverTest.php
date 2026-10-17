<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Tests\Unit;

use FourViewture\Docshots\Materialize\FileFieldResolver;
use PHPUnit\Framework\TestCase;

final class FileFieldResolverTest extends TestCase
{
    private array $backup = [];

    protected function setUp(): void
    {
        $this->backup = [$GLOBALS['TCA'] ?? null, $GLOBALS['TYPO3_CONF_VARS'] ?? null];
        $GLOBALS['TYPO3_CONF_VARS']['GFX']['imagefile_ext'] = 'gif,jpg,jpeg,png,svg,webp';
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['mediafile_ext'] = 'mp3,mp4,youtube';
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['textfile_ext'] = 'txt,html';
        $GLOBALS['TCA']['tt_content'] = [
            'columns' => [
                'header' => ['config' => ['type' => 'input']],
                'image' => ['config' => ['type' => 'file', 'allowed' => 'common-image-types']],
                'assets' => ['config' => ['type' => 'file', 'allowed' => 'common-media-types']],
                'media' => ['config' => ['type' => 'file']],
                'icon' => ['config' => ['type' => 'file', 'overrideChildTca' => ['types' => [2 => ['showitem' => 'x']]]]],
                'video' => ['config' => ['type' => 'file', 'allowed' => 'mp4']],
                'gallery' => ['config' => ['type' => 'file', 'allowed' => 'jpg,png', 'minitems' => 3]],
                'legacy' => ['config' => ['type' => 'inline', 'foreign_table' => 'sys_file_reference']],
            ],
            'types' => [
                'teaser' => ['columnsOverrides' => ['media' => ['config' => ['allowed' => 'pdf']]]],
            ],
        ];
    }

    protected function tearDown(): void
    {
        [$GLOBALS['TCA'], $GLOBALS['TYPO3_CONF_VARS']] = $this->backup;
    }

    public function testDummyPerFileField(): void
    {
        $tabs = [['fields' => ['header', 'image', 'assets', 'media', 'icon', 'video', 'gallery', 'legacy']]];
        self::assertSame([
            'image' => [FileFieldResolver::SVG],
            'assets' => [FileFieldResolver::SVG],
            'media' => [FileFieldResolver::PDF],
            'icon' => [FileFieldResolver::SVG],
            'gallery' => [FileFieldResolver::JPG, FileFieldResolver::JPG, FileFieldResolver::JPG],
            'legacy' => [FileFieldResolver::PDF],
        ], (new FileFieldResolver())->dummies('text', $tabs, []));
    }

    public function testSampleFilesAndColumnsOverridesWin(): void
    {
        $resolver = new FileFieldResolver();
        self::assertSame([], $resolver->dummies('text', [['fields' => ['image']]], ['image']));
        $GLOBALS['TCA']['tt_content']['types']['teaser']['columnsOverrides']['image']['config']['allowed'] = 'pdf';
        self::assertSame(['image' => [FileFieldResolver::PDF]], $resolver->dummies('teaser', [['fields' => ['image']]], []));
    }
}
