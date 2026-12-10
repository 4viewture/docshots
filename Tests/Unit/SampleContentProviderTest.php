<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Tests\Unit;

use FourViewture\Docshots\Materialize\SampleContentProvider;
use PHPUnit\Framework\TestCase;

final class SampleContentProviderTest extends TestCase
{
    public function testVariantSampleContentOverridesTypeSampleContent(): void
    {
        $sample = (new SampleContentProvider())->forType(
            'textmedia',
            null,
            ['fields' => ['header' => 'Defaults']],
            ['fields' => ['header' => 'Type', 'subheader' => 'Type'], 'files' => ['assets' => ['a.jpg', 'b.jpg']]],
            1,
            ['fields' => ['header' => 'Variant'], 'files' => ['assets' => ['single.jpg']]]
        );

        self::assertSame('Variant', $sample['fields']['header']);
        self::assertSame('Type', $sample['fields']['subheader']);
        self::assertSame(['single.jpg'], $sample['files']['assets']);
    }

    public function testWithoutVariantSampleContentTheTypeSampleContentIsUsed(): void
    {
        $sample = (new SampleContentProvider())->forType(
            'textmedia',
            null,
            [],
            ['files' => ['assets' => ['a.jpg', 'b.jpg']]],
            1
        );

        self::assertSame(['a.jpg', 'b.jpg'], $sample['files']['assets']);
    }
}
