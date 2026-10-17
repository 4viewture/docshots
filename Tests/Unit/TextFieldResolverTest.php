<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Tests\Unit;

use FourViewture\Docshots\Materialize\TextFieldResolver;
use PHPUnit\Framework\TestCase;

final class TextFieldResolverTest extends TestCase
{
    private mixed $backup = null;

    protected function setUp(): void
    {
        $this->backup = $GLOBALS['TCA'] ?? null;
        $GLOBALS['TCA']['tt_content'] = [
            'columns' => [
                'header' => ['config' => ['type' => 'input']],
                'tx_quote' => ['config' => ['type' => 'text']],
                'tx_teaser' => ['config' => ['type' => 'text', 'enableRichtext' => true]],
                'tx_author_name' => ['config' => ['type' => 'input', 'max' => 10]],
                'tx_kicker' => ['config' => ['type' => 'input']],
                'tx_mail' => ['config' => ['type' => 'email']],
                'tx_button_link' => ['config' => ['type' => 'link']],
                'header_link' => ['config' => ['type' => 'link']],
                'tx_count' => ['config' => ['type' => 'input', 'eval' => 'trim,int']],
                'tx_number' => ['config' => ['type' => 'number']],
                'tx_date' => ['config' => ['type' => 'datetime']],
                'tx_readonly' => ['config' => ['type' => 'input', 'readOnly' => true]],
                'tx_code' => ['config' => ['type' => 'text', 'renderType' => 'codeEditor']],
                'layout' => ['config' => ['type' => 'select']],
            ],
            'types' => [
                'quote' => ['columnsOverrides' => ['tx_quote' => ['config' => ['enableRichtext' => true]]]],
            ],
        ];
    }

    protected function tearDown(): void
    {
        $GLOBALS['TCA'] = $this->backup;
    }

    public function testFillsTextLikeFieldsOnly(): void
    {
        $tabs = [['fields' => array_keys($GLOBALS['TCA']['tt_content']['columns'])], ['fields' => ['tx_quote', 'unknown']]];
        self::assertSame([
            'tx_quote' => TextFieldResolver::PLAIN,
            'tx_teaser' => TextFieldResolver::RICH,
            'tx_author_name' => 'Lorem',
            'tx_kicker' => TextFieldResolver::SENTENCE,
            'tx_mail' => TextFieldResolver::EMAIL,
            'tx_button_link' => TextFieldResolver::URL,
        ], (new TextFieldResolver())->defaults('text', $tabs, ['header']));
    }

    public function testColumnsOverridesOfTheType(): void
    {
        self::assertSame(['tx_quote' => TextFieldResolver::RICH], (new TextFieldResolver())->defaults('quote', [['fields' => ['tx_quote']]], []));
    }
}
