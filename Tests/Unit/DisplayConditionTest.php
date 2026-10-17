<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Tests\Unit;

use FourViewture\Docshots\Discovery\DisplayCondition;
use PHPUnit\Framework\TestCase;

final class DisplayConditionTest extends TestCase
{
    private function lookup(array $row): callable
    {
        return static fn (string $field): ?string => isset($row[$field]) ? (string)$row[$field] : null;
    }

    public function testFieldOperators(): void
    {
        $row = ['a' => '25', 'b' => '', 'c' => '3'];
        self::assertTrue(DisplayCondition::evaluate('FIELD:a:=:25', $this->lookup($row)));
        self::assertFalse(DisplayCondition::evaluate('FIELD:a:!=:25', $this->lookup($row)));
        self::assertTrue(DisplayCondition::evaluate('FIELD:a:IN:0,25,26', $this->lookup($row)));
        self::assertTrue(DisplayCondition::evaluate('FIELD:a:>:10', $this->lookup($row)));
        self::assertTrue(DisplayCondition::evaluate('FIELD:b:REQ:false', $this->lookup($row)));
        self::assertTrue(DisplayCondition::evaluate('FIELD:c:-:1-5', $this->lookup($row)));
        self::assertTrue(DisplayCondition::evaluate('FIELD:c:BIT:1', $this->lookup($row)));
    }

    public function testNestedAndOr(): void
    {
        $condition = ['AND' => ['FIELD:a:=:1', ['OR' => ['FIELD:b:=:x', 'FIELD:b:=:y']]]];
        self::assertTrue(DisplayCondition::evaluate($condition, $this->lookup(['a' => '1', 'b' => 'y'])));
        self::assertFalse(DisplayCondition::evaluate($condition, $this->lookup(['a' => '1', 'b' => 'z'])));
    }

    public function testPlainListIsTreatedLikeAnd(): void
    {
        $condition = ['FIELD:a:=:1', 'FIELD:b:=:x'];
        self::assertTrue(DisplayCondition::evaluate($condition, $this->lookup(['a' => '1', 'b' => 'x'])));
        self::assertFalse(DisplayCondition::evaluate($condition, $this->lookup(['a' => '1', 'b' => 'y'])));
        self::assertFalse(DisplayCondition::evaluate(['FIELD:a:=:2'], $this->lookup(['a' => '1'])));
    }

    public function testUnknownConditionsAreVisible(): void
    {
        self::assertTrue(DisplayCondition::evaluate('REC:NEW:true', $this->lookup([])));
        self::assertTrue(DisplayCondition::evaluate('FIELD:unknown:=:1', $this->lookup([])));
    }
}
