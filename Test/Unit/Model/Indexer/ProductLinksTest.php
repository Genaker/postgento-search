<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Indexer;

use Genaker\PgSearch\Model\Indexer\ProductLinks;
use Genaker\PgSearch\Model\Links\Generator;
use Genaker\PgSearch\Model\Vector\Settings;
use PHPUnit\Framework\TestCase;

class ProductLinksTest extends TestCase
{
    public function testReindexOfEverythingChangesNoLinksWhenSwitchedOff(): void
    {
        $generator = $this->createMock(Generator::class);
        $generator->expects(self::never())->method('run');
        $indexer = new ProductLinks($generator, $this->createStub(Settings::class));
        $indexer->executeFull();
        $indexer->executeRow(5);
    }

    public function testOnlyTheGivenProductsAreMade(): void
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('isLinksEnabled')->willReturn(true);
        $asked = [];
        $generator = $this->createStub(Generator::class);
        $generator->method('run')->willReturnCallback(function (array $products = []) use (&$asked) {
            $asked[] = $products;
            return ['products' => 0, 'changed' => 0];
        });
        $indexer = new ProductLinks($generator, $settings);
        $indexer->executeFull();
        $indexer->executeList(['5', '6']);
        $indexer->executeRow('7');
        $indexer->execute(['8']);
        self::assertSame([[], [5, 6], [7], [8]], $asked);
    }

    public function testAnEmptyListDoesNotMeanAllProducts(): void
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('isLinksEnabled')->willReturn(true);
        $generator = $this->createMock(Generator::class);
        $generator->expects(self::never())->method('run');
        (new ProductLinks($generator, $settings))->executeList([]);
    }
}
