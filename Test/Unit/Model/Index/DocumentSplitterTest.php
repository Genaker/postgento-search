<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Index;

use Genaker\PgSearch\Model\Index\DocumentSplitter;
use Genaker\PgSearch\Model\Text\SortKey;
use Genaker\PgSearch\Model\Text\Token;
use Genaker\PgSearch\Model\Text\Words;
use PHPUnit\Framework\TestCase;

class DocumentSplitterTest extends TestCase
{
    private const MAPPING = [
        'name' => ['type' => 'text', 'fields' => ['keyword' => [], 'sort_name' => []]],
        'sku' => ['type' => 'text', 'fields' => ['keyword' => []]],
        'color' => ['type' => 'integer'],
        'price_0_1' => ['type' => 'double'],
        'position_category_3' => ['type' => 'integer', 'index' => false],
        'name_category_3' => ['type' => 'text', 'index' => false],
        'status' => ['type' => 'integer'],
    ];

    private function split(array $document): array
    {
        return (new DocumentSplitter(new Token(), new Words(), new SortKey()))->split(
            5,
            $document,
            self::MAPPING,
            ['classes' => ['name' => 'B', 'sku' => 'A'], 'facets' => ['color']]
        );
    }

    public function testEveryValueGoesToItsPlace(): void
    {
        $parts = $this->split(['name' => 'Yoga <b>Strap</b>', 'sku' => '24-MB01', 'color' => [49, 50], 'price_0_1' => '12.50']);
        self::assertSame([['color', '49'], ['color', '50']], $parts['facets']);
        self::assertSame(['price_0_1' => 12.5], $parts['numbers']);
        self::assertSame(5, $parts['row']['id']);
        self::assertStringNotContainsString('<b>', $parts['row']['b']);
        self::assertStringContainsString('24', $parts['row']['a']);
    }

    public function testWhatMagentoNeverFiltersByIsNotAFilterValue(): void
    {
        $parts = $this->split(['position_category_3' => '-7', 'name_category_3' => 'Bags', 'status' => 1]);
        self::assertSame(['status=1'], $parts['row']['t']);
        self::assertSame(['position_category_3' => -7.0, 'status' => 1.0], $parts['numbers']);
        self::assertSame('Bags', $parts['row']['s']->name_category_3);
    }

    public function testOnlyFieldsThatMagentoSortsByGetASortValue(): void
    {
        self::assertSame(['name' => (new SortKey())->of('Joust Bag')], $this->split(['name' => 'Joust Bag', 'sku' => 'AB'])['sorts']);
    }
}
