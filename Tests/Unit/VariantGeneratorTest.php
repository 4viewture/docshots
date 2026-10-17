<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Tests\Unit;

use FourViewture\Docshots\Tests\Unit\Fixtures\TextmediaDefinition;
use FourViewture\Docshots\Variant\VariantGenerator;
use PHPUnit\Framework\TestCase;

final class VariantGeneratorTest extends TestCase
{
    /**
     * @return array{0: array, 1: array, 2: array}
     */
    private function input(): array
    {
        $definition = TextmediaDefinition::textmedia();
        $varied = [];
        $base = ['CType' => 'textmedia'];
        foreach ($definition['variableFields'] as $field => $spec) {
            $varied[$field] = ['default' => $spec['default'], 'values' => array_map('strval', array_keys($spec['values']))];
            $base[$field] = $spec['default'];
        }
        return [$varied, $definition['variableFields'], $base];
    }

    public function testSingleStrategy(): void
    {
        [$varied, $all, $base] = $this->input();
        $variants = (new VariantGenerator())->generate($varied, $all, $base, 'single');

        self::assertSame('default', array_key_first($variants));
        self::assertSame([], $variants['default']['settings']);
        self::assertArrayHasKey('imageorient-25', $variants);
        self::assertArrayHasKey('imagecols-3', $variants);
        self::assertArrayHasKey('frame_class-none', $variants);
        self::assertSame(['imageorient' => '25'], $variants['imageorient-25']['settings']);
        // default + 2 imageorient + 2 imagecols + 1 layout + 1 frame_class
        self::assertCount(7, $variants);
    }

    public function testDisplayCondResetsHiddenFields(): void
    {
        [$varied, $all, $base] = $this->input();
        $variants = (new VariantGenerator())->generate($varied, $all, $base, 'full');

        foreach ($variants as $variant) {
            $settings = $variant['settings'];
            if (($settings['frame_class'] ?? 'default') === 'none') {
                self::assertArrayNotHasKey('layout', $settings, 'layout is hidden when frame_class=none');
            }
        }
        // 3 * 3 * (2 layouts with frame default + 1 with frame none) = 27
        self::assertCount(27, $variants);
    }

    public function testPairwiseCoversAllPairsWithFewerVariants(): void
    {
        [$varied, $all, $base] = $this->input();
        $variants = (new VariantGenerator())->generate($varied, $all, $base, 'pairwise');

        self::assertLessThan(27, count($variants));
        $seen = [];
        foreach ($variants as $variant) {
            $row = $variant['settings'] + $base;
            $seen[$row['imageorient'] . '|' . $row['imagecols']] = true;
        }
        self::assertCount(9, $seen, 'every imageorient/imagecols pair appears');
    }

    public function testMaxVariantsCaps(): void
    {
        [$varied, $all, $base] = $this->input();
        self::assertCount(5, (new VariantGenerator())->generate($varied, $all, $base, 'full', 5));
    }

    public function testNoneStrategyOnlyDefault(): void
    {
        [$varied, $all, $base] = $this->input();
        self::assertSame(['default'], array_keys((new VariantGenerator())->generate($varied, $all, $base, 'none')));
    }
}
