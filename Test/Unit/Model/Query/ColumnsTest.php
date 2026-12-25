<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Query;

use Genaker\PgSearch\Model\Query\Columns;
use PHPUnit\Framework\TestCase;

class ColumnsTest extends TestCase
{
    private function columns(): Columns
    {
        return new Columns(
            ['price_0_1' => 2, 'name' => 3, 'year' => 4],
            [
                'price_0_1' => ['type' => 'double'],
                'name' => ['type' => 'text', 'fields' => ['sort_name' => ['type' => 'keyword']]],
                'year' => ['type' => 'keyword'],
            ]
        );
    }

    public function testPriceAndNameDoNotOpenTheTextTable(): void
    {
        $columns = $this->columns();
        self::assertTrue($columns->isNumber('price_0_1'));
        self::assertSame('h.n2', $columns->number('price_0_1'));
        self::assertSame('h.s3 COLLATE "C"', $columns->sortString('name.sort_name'));
        self::assertFalse($columns->needsText());
        self::assertSame("lower(x.strs->>'brand')", $columns->sortString('brand'));
        self::assertTrue($columns->needsText());
    }

    public function testFieldThatNoDocumentHasIsNull(): void
    {
        self::assertSame('NULL::float8', $this->columns()->number('price_9_9'));
        self::assertFalse($this->columns()->isNumber('price_9_9'));
        self::assertFalse($this->columns()->isNumber('year'), 'digits in a text field stay a text');
    }

    public function testFieldsThatHaveNoColumnOfTheirOwnAreInTheArray(): void
    {
        $columns = new Columns(
            ['position_category_7' => 900, 'position_category_8' => 902, 'name' => 903],
            ['name' => ['type' => 'text', 'fields' => ['sort_name' => ['type' => 'keyword']]]]
        );
        self::assertSame(['h.n900', 'h.vals[2]'], [$columns->number('position_category_7'), $columns->number('position_category_8')]);
        self::assertSame("lower(x.strs->>'name')", $columns->sortString('name.sort_name'));
    }

    public function testFilterGoesThroughTheSetsWhenProductsShareThem(): void
    {
        self::assertSame("h.facets && '{1,2}'::int[]", $this->columns()->facet([1, 2]));
        self::assertSame(
            'h.fs = ANY(ARRAY(SELECT fs FROM "products_s" WHERE facets && \'{1,2}\'::int[]))',
            (new Columns([], [], 'products_s'))->facet([1, 2])
        );
    }

    public function testNameOfAFieldIsQuoted(): void
    {
        self::assertSame("x.strs->>'it''s'", $this->columns()->string("it's.keyword"));
        self::assertSame("px.strs->>'sku'", $this->columns()->pageString('sku', 'px'));
    }
}
