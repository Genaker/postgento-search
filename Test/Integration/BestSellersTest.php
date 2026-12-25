<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Integration;

use Genaker\PgSearch\Cron\BestSellers;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DbIsolation;

#[
    DbIsolation(false),
    DataFixture(ProductFixture::class, ['name' => 'Fleece Jacket', 'sku' => 'pgs-first', 'url_key' => 'pgs-first', 'price' => 50], 'first'),
    DataFixture(ProductFixture::class, ['name' => 'Fleece Jacket', 'sku' => 'pgs-second', 'url_key' => 'pgs-second', 'price' => 40], 'second'),
    DataFixture(ProductFixture::class, ['name' => 'Fleece Jacket', 'sku' => 'pgs-third', 'url_key' => 'pgs-third', 'price' => 30], 'third'),
    DataFixture(ProductFixture::class, ['name' => 'Water Bottle', 'sku' => 'pgs-bottle', 'price' => 10], 'bottle'),
]
class BestSellersTest extends VectorTestCase
{
    /** @var int[] */
    private array $orders = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->run('DROP TABLE IF EXISTS "' . $this->db->tableName('pgsearch_sales') . '"');
        $this->reindex();
    }

    protected function tearDown(): void
    {
        $resource = $this->objects->get(ResourceConnection::class);
        foreach ($this->orders as $id) {
            $resource->getConnection()->delete($resource->getTableName('sales_order'), ['entity_id = ?' => $id]);
        }
        $this->db->run('DROP TABLE IF EXISTS "' . $this->db->tableName('pgsearch_sales') . '"');
        parent::tearDown();
    }

    private function order(string $fixture, int $pieces = 1, string $state = 'processing', string $when = '-1 day'): void
    {
        $resource = $this->objects->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $connection->insert(
            $resource->getTableName('sales_order'),
            ['state' => $state, 'store_id' => 1, 'created_at' => gmdate('Y-m-d H:i:s', strtotime($when))]
        );
        $this->orders[] = $order = (int)$connection->lastInsertId($resource->getTableName('sales_order'));
        $connection->insert(
            $resource->getTableName('sales_order_item'),
            ['order_id' => $order, 'product_id' => $this->id($fixture), 'qty_ordered' => $pieces, 'store_id' => 1]
        );
    }

    private function ids(string ...$fixtures): array
    {
        return array_map($this->id(...), $fixtures);
    }

    private function collect(): void
    {
        $this->objects->create(BestSellers::class)->execute();
    }

    public function testMoreOrdersMeanAHigherPlaceAndTheSettingTurnsItOff(): void
    {
        $this->order('second');
        $this->order('third');
        $this->order('third');
        self::assertSame($this->ids('first', 'second', 'third'), $this->search('fleece jacket'), 'off by default');
        $this->collect();
        self::assertNull($this->db->value("SELECT to_regclass('pgsearch_sales')"), 'nothing is collected while it is off');

        $this->setting('postgres_best_sellers', '1');
        self::assertSame($this->ids('first', 'second', 'third'), $this->search('fleece jacket'), 'before cron has run');
        $this->collect();
        self::assertSame($this->ids('third', 'second', 'first'), $this->search('fleece jacket'));

        $this->setting('postgres_best_sellers', '0');
        self::assertSame($this->ids('first', 'second', 'third'), $this->search('fleece jacket'));
    }

    public function testOnlyRecentOrdersThatWereNotCanceledCountAndPiecesDoNot(): void
    {
        $this->setting('postgres_best_sellers', '1');
        $this->order('first', 1, 'canceled');
        $this->order('first', 1, 'complete', '-100 days');
        $this->order('second', 1000);
        $this->order('third');
        $this->order('third');
        $this->collect();
        self::assertSame($this->ids('third', 'second', 'first'), $this->search('fleece jacket'));

        // The next run forgets what is not sold any more
        $resource = $this->objects->get(ResourceConnection::class);
        $resource->getConnection()->update($resource->getTableName('sales_order'), ['state' => 'canceled'], ['entity_id IN (?)' => $this->orders]);
        $this->collect();
        self::assertSame(0, (int)$this->db->value('SELECT count(*) FROM "' . $this->db->tableName('pgsearch_sales') . '"'));
        self::assertSame($this->ids('first', 'second', 'third'), $this->search('fleece jacket'));
    }

    public function testAnArticleNumberIsFoundWithoutSales(): void
    {
        $this->setting('postgres_best_sellers', '1');
        $this->order('second');
        $this->collect();
        $products = $this->objects->create(ProductRepositoryInterface::class);
        foreach (['first', 'second', 'third'] as $fixture) {
            $products->save($products->getById($this->id($fixture), true)->addData(['name' => 'Jacket MB01x']));
        }
        $this->reindex();
        self::assertSame($this->ids('first', 'second', 'third'), $this->search('mb01x'));
        self::assertSame($this->ids('second', 'first', 'third'), $this->search('jacket mb01x'));
    }

    public function testAProductThatDoesNotMatchIsNotAdded(): void
    {
        $this->setting('postgres_best_sellers', '1');
        $this->order('bottle');
        $this->collect();
        self::assertSame($this->ids('first', 'second', 'third'), $this->search('fleece jacket'));
    }

    public function testWorksTogetherWithTheSearchByMeaning(): void
    {
        $this->setting('vector_enabled', '1');
        $this->reindex();
        $this->vectorize();
        $before = $this->search('fleece jacket');
        $this->order('third');
        $this->setting('postgres_best_sellers', '1');
        $this->collect();
        $after = $this->search('fleece jacket');
        self::assertSame($this->id('third'), $after[0]);
        self::assertEqualsCanonicalizing($before, $after);
    }
}
