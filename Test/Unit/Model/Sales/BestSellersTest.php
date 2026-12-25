<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Sales;

use Genaker\PgSearch\Cron\BestSellers as Cron;
use Genaker\PgSearch\Model\Db;
use Genaker\PgSearch\Model\Sales\BestSellers;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BestSellersTest extends TestCase
{
    private function bestSellers(string $engine, bool $on, mixed $found): BestSellers
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn($engine);
        $config->method('isSetFlag')->willReturn($on);
        $db = $this->createStub(Db::class);
        $db->method('tableName')->willReturnCallback(static fn (string $name) => 'pre_' . $name);
        $db->method('value')->willReturn($found);
        return new BestSellers($db, $this->createStub(ResourceConnection::class), $config);
    }

    public function testTheMostOrderedProductGetsHalfOfItsRelevanceOnTop(): void
    {
        $boosts = $this->bestSellers('postgres', true, null)->boosts([7 => 1, 8 => 10, 9 => 1000]);
        self::assertSame([7, 8, 9], array_keys($boosts));
        self::assertSame(1.5, $boosts[9]);
        self::assertGreaterThan(1, $boosts[7]);
        self::assertGreaterThan($boosts[7], $boosts[8]);
        self::assertGreaterThan(1.15, $boosts[8], 'one very popular product does not hide the others');
        self::assertSame([], $this->bestSellers('postgres', true, null)->boosts([]));
    }

    #[DataProvider('cases')]
    public function testTable(string $engine, bool $on, mixed $found, string $expected): void
    {
        self::assertSame($expected, $this->bestSellers($engine, $on, $found)->table());
    }

    public static function cases(): array
    {
        return [
            'on' => ['postgres', true, 'pre_pgsearch_sales', 'pre_pgsearch_sales'],
            'off' => ['postgres', false, 'pre_pgsearch_sales', ''],
            'not collected yet' => ['postgres', true, null, ''],
            'another engine' => ['opensearch', true, 'pre_pgsearch_sales', ''],
        ];
    }

    public function testCronCollectsOnlyWhenItIsOn(): void
    {
        foreach ([[true, 1], [false, 0]] as [$on, $times]) {
            $sales = $this->createMock(BestSellers::class);
            $sales->method('isEnabled')->willReturn($on);
            $sales->expects(self::exactly($times))->method('refresh');
            (new Cron($sales))->execute();
        }
    }
}
