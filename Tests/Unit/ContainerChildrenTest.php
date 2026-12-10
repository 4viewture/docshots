<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Tests\Unit;

use FourViewture\Docshots\Materialize\ContainerChildren;
use PHPUnit\Framework\TestCase;

final class ContainerChildrenTest extends TestCase
{
    private mixed $backup = null;

    protected function setUp(): void
    {
        $this->backup = $GLOBALS['TCA'] ?? null;
        $GLOBALS['TCA']['tt_content'] = [
            'types' => ['textmedia' => [], 'accordion' => [], 'accordion_item' => [], 'twoclick' => [], 'cols' => [], 'text' => [], 'list' => [], 'stage' => [], 'slider' => []],
            'containerConfiguration' => [
                'accordion' => ['grid' => [[['colPos' => 10000, 'allowed' => ['CType' => 'accordion_item,textmedia,']]]]],
                'accordion_item' => ['grid' => [[['colPos' => 10000]]]],
                'twoclick' => ['grid' => [[['colPos' => 10000]]]],
                'slider' => ['grid' => [[['colPos' => 10001, 'allowed' => ['CType' => 'list,stage']]]]],
                'cols' => ['grid' => [[['colPos' => 201, 'allowed' => ['CType' => 'missing,text']], ['colPos' => 202, 'disallowed' => ['CType' => 'textmedia']]]]],
            ],
        ];
    }

    protected function tearDown(): void
    {
        $GLOBALS['TCA'] = $this->backup;
    }

    public function testNestedContainersGetItemsWithContent(): void
    {
        $item = ['colPos' => 10000, 'CType' => 'textmedia', 'count' => 1, 'fields' => [], 'children' => []];
        self::assertSame([
            ['colPos' => 10000, 'CType' => 'accordion_item', 'count' => 3, 'fields' => [], 'children' => [$item]],
        ], (new ContainerChildren())->plan('accordion'));
    }

    public function testColumnsRespectAllowedAndDisallowed(): void
    {
        $plan = (new ContainerChildren())->plan('cols');
        self::assertSame([[201, 'text']], array_map(static fn (array $node): array => [$node['colPos'], $node['CType']], $plan));
        self::assertSame([], (new ContainerChildren())->plan('textmedia'));
    }

    public function testSingleColumnContainersAreListsMultiColumnOnePerColumn(): void
    {
        self::assertSame(3, (new ContainerChildren())->plan('twoclick')[0]['count']);
        self::assertSame([1], array_column((new ContainerChildren())->plan('cols'), 'count'));
    }

    public function testPluginsAreNotChosenAutomatically(): void
    {
        self::assertSame('stage', (new ContainerChildren())->plan('slider')[0]['CType']);
    }

    public function testParentForChildOnlyTypes(): void
    {
        $containers = new ContainerChildren();
        self::assertSame(['CType' => 'accordion', 'colPos' => 10000], $containers->parentFor('accordion_item'));
        // allowed in the accordion too, but no container – stays on its own
        self::assertNull($containers->parentFor('textmedia'));
        self::assertNull($containers->parentFor('accordion'));
        self::assertNull($containers->parentFor('accordion_item', ['parent' => false]));
        self::assertSame(['CType' => 'cols', 'colPos' => 201], $containers->parentFor('accordion_item', ['parent' => ['CType' => 'cols']]));
    }

    public function testRegistryOverride(): void
    {
        $plan = (new ContainerChildren())->plan('accordion', ['children' => [
            ['CType' => 'accordion_item', 'count' => 2, 'fields' => ['header' => 'Frage'], 'children' => [['CType' => 'text', 'fields' => ['bodytext' => 'Antwort']]]],
        ]]);
        self::assertSame(10000, $plan[0]['colPos']);
        self::assertSame(2, $plan[0]['count']);
        self::assertSame(['header' => 'Frage'], $plan[0]['fields']);
        self::assertSame([['colPos' => 10000, 'CType' => 'text', 'count' => 1, 'fields' => ['bodytext' => 'Antwort'], 'children' => []]], $plan[0]['children']);
    }
}
