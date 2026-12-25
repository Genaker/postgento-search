<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Integration;

use Genaker\PgSearch\Model\Indexer\Batch\ProductFacts;
use Genaker\PgSearch\Plugin\ConfigurableChildren;
use Genaker\PgSearch\Plugin\InStockProducts;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Action;
use Magento\CatalogInventory\Model\ResourceModel\Stock\Status;
use Magento\CatalogSearch\Model\Indexer\Fulltext\Action\DataProvider;
use Magento\CatalogSearch\Model\Indexer\Plugin\StockedProductsFilterPlugin;
use Magento\ConfigurableProduct\Plugin\CatalogSearch\Model\Indexer\Fulltext\Action\DataProvider\GetProductChildIds;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * The plugins that work on a batch have to give exactly what the plugins of Magento give, whose places they take
 *
 * @magentoDbIsolation disabled
 * @magentoAppIsolation enabled
 */
class BatchTest extends TestCase
{
    private const STORE = 1;

    private DataProvider $provider;

    protected function setUp(): void
    {
        $this->provider = Bootstrap::getObjectManager()->get(DataProvider::class);
    }

    /**
     * @magentoDataFixture Magento/ConfigurableProduct/_files/configurable_products.php
     */
    public function testProductsOutOfStockAreLeftOut(): void
    {
        $ids = $this->ids(['simple_10', 'simple_20', 'simple_30', 'simple_40', 'configurable']);
        $connection = Bootstrap::getObjectManager()->get(ResourceConnection::class)->getConnection();
        $table = Bootstrap::getObjectManager()->get(Status::class)->getMainTable();
        $connection->update($table, ['stock_status' => 0], ['product_id = ?' => $ids['simple_20']]);
        // A product without a row has no known status, and Magento leaves it out too
        $connection->delete($table, ['product_id = ?' => $ids['simple_30']]);
        $index = array_fill_keys(array_values($ids), ['name' => 'any']);

        $magento = $this->apply(StockedProductsFilterPlugin::class, $index, $ids['configurable'], 'configurable');
        $ours = $this->apply(InStockProducts::class, $index, $ids['configurable'], 'configurable');

        self::assertSame($magento, $ours);
        self::assertArrayHasKey($ids['simple_10'], $ours[0]);
        self::assertArrayNotHasKey($ids['simple_20'], $ours[0]);
        self::assertArrayNotHasKey($ids['simple_30'], $ours[0]);
    }

    /**
     * @magentoDataFixture Magento/ConfigurableProduct/_files/configurable_products.php
     */
    public function testVariantsOfAnotherWebsiteAreLeftOut(): void
    {
        $ids = $this->ids(['simple_10', 'simple_20', 'simple_30', 'simple_40', 'configurable']);
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $resource->getConnection()->delete(
            $resource->getTableName('catalog_product_website'),
            ['product_id = ?' => $ids['simple_10']]
        );
        $index = array_fill_keys(array_values($ids), ['name' => 'any']);
        $action = Bootstrap::getObjectManager()->get(Action::class);
        $kept = [];
        foreach ([Visibility::VISIBILITY_BOTH, Visibility::VISIBILITY_NOT_VISIBLE] as $visibility) {
            foreach ([0, self::STORE] as $store) {
                $action->updateAttributes([$ids['configurable']], ['visibility' => $visibility], $store);
                foreach (['configurable', 'simple_20'] as $sku) {
                    $type = $sku === 'configurable' ? 'configurable' : 'simple';
                    $magento = $this->apply(GetProductChildIds::class, $index, $ids[$sku], $type);
                    $ours = $this->apply(ConfigurableChildren::class, $index, $ids[$sku], $type);
                    self::assertSame($magento, $ours, sprintf('%s, visibility %d, store %d', $sku, $visibility, $store));
                    $kept[] = count($ours[0]);
                }
            }
        }
        self::assertContains(2, $kept, 'One variant and the product itself stay');
        self::assertContains(5, $kept, 'Nothing is left out of a product that nobody sees');
    }

    /**
     * @magentoDataFixture Magento/ConfigurableProduct/_files/configurable_products.php
     */
    public function testNextBatchForgetsTheOneBefore(): void
    {
        $id = $this->ids(['simple_10'])['simple_10'];
        $facts = Bootstrap::getObjectManager()->create(ProductFacts::class);
        $facts->startBatch([$id, [$id]]);
        self::assertSame([$id => true], $facts->inStock([$id]));

        $connection = Bootstrap::getObjectManager()->get(ResourceConnection::class)->getConnection();
        $table = Bootstrap::getObjectManager()->get(Status::class)->getMainTable();
        $connection->update($table, ['stock_status' => 0], ['product_id = ?' => $id]);
        self::assertSame([$id => true], $facts->inStock([$id]), 'Within a batch nothing is read again');

        $facts->startBatch([$id]);
        self::assertSame([], $facts->inStock([$id]));
        self::assertNull($facts->visibility(999999, self::STORE));
    }

    /**
     * @magentoDataFixture Magento/ConfigurableProduct/_files/configurable_products.php
     */
    public function testWithAnotherEngineMagentoDoesTheWork(): void
    {
        $id = $this->ids(['simple_10'])['simple_10'];
        $config = Bootstrap::getObjectManager()->get(MutableScopeConfigInterface::class);
        $config->setValue('catalog/search/engine', 'opensearch');
        $facts = $this->createMock(ProductFacts::class);
        $facts->expects(self::never())->method('inStock');
        $facts->expects(self::never())->method('visibility');
        foreach ([InStockProducts::class, ConfigurableChildren::class] as $plugin) {
            $kept = Bootstrap::getObjectManager()->create($plugin, ['facts' => $facts])->beforePrepareProductIndex(
                $this->provider,
                [$id => ['name' => 'any']],
                ['entity_id' => $id, 'type_id' => 'configurable'],
                self::STORE
            );
            self::assertSame([$id], array_keys($kept[0]));
        }
        $config->clean();
    }

    /**
     * @return array{0: array, 1: array, 2: int}
     */
    private function apply(string $plugin, array $index, int $id, string $type): array
    {
        return Bootstrap::getObjectManager()->create($plugin, $this->fresh())->beforePrepareProductIndex(
            $this->provider,
            $index,
            ['entity_id' => $id, 'type_id' => $type],
            self::STORE
        );
    }

    /**
     * Objects that remember products, made anew so that a change in the test is seen
     */
    private function fresh(): array
    {
        return [
            'facts' => Bootstrap::getObjectManager()->create(ProductFacts::class),
            'productRepository' => Bootstrap::getObjectManager()->create(ProductRepositoryInterface::class),
        ];
    }

    /**
     * @param string[] $skus
     * @return array<string, int>
     */
    private function ids(array $skus): array
    {
        $products = Bootstrap::getObjectManager()->create(ProductRepositoryInterface::class);
        $ids = [];
        foreach ($skus as $sku) {
            $ids[$sku] = (int)$products->get($sku)->getId();
        }
        return $ids;
    }
}
