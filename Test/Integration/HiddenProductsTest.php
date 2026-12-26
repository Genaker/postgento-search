<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Integration;

use Genaker\PgSearch\Model\Admin\ProductSearch;
use Genaker\PgSearch\Model\Db;
use Genaker\PgSearch\Model\Index\Store;
use Genaker\PgSearch\Model\Query\Executor;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\Catalog\Test\Fixture\SelectAttribute as SelectAttributeFixture;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\CatalogSearch\Model\ResourceModel\Search\Collection as SearchCollection;
use Magento\CatalogSearch\Ui\DataProvider\Product\AddFulltextFilterToCollection;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\TestFramework\Catalog\Model\Layer\QuickSearchByQuery;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureStorage;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * An admin finds every product in the search index, and a customer only those that the shop shows
 */
#[
    DbIsolation(false),
    DataFixture(
        SelectAttributeFixture::class,
        ['attribute_code' => 'pgh_maker', 'is_searchable' => 1, 'options' => ['wombatec', 'dingotec']],
        'maker'
    ),
    DataFixture(ProductFixture::class, ['name' => 'Quokka jacket', 'sku' => 'PGH-JKT'], 'seen'),
    DataFixture(
        ProductFixture::class,
        ['name' => 'Quokka jacket blue', 'sku' => 'PGH-JKT-XL-Blue', 'visibility' => Visibility::VISIBILITY_NOT_VISIBLE,
            'custom_attributes' => [['attribute_code' => 'pgh_maker', 'value' => '$maker.wombatec$'],
                ['attribute_code' => 'description', 'value' => '<p>Made of numbat&amp;wool</p>']]],
        'variant'
    ),
    DataFixture(ProductFixture::class, ['name' => 'Quokka hat', 'sku' => 'PGH-HAT', 'status' => Status::STATUS_DISABLED], 'off'),
    DataFixture(
        ProductFixture::class,
        ['name' => 'Quokka scarf', 'sku' => 'PGH-SCARF', 'extension_attributes' => ['stock_item' => ['qty' => 0, 'is_in_stock' => false]]],
        'empty'
    ),
]
class HiddenProductsTest extends TestCase
{
    private ObjectManagerInterface $objects;
    private DataFixtureStorage $fixtures;

    protected function setUp(): void
    {
        $this->objects = Bootstrap::getObjectManager();
        $this->fixtures = DataFixtureStorageManager::getStorage();
        $this->objects->get(IndexerRegistry::class)->get('catalogsearch_fulltext')->reindexAll();
    }

    protected function tearDown(): void
    {
        $this->objects->get(MutableScopeConfigInterface::class)->clean();
    }

    /**
     * @return int[]
     */
    private function ids(string ...$fixtures): array
    {
        $ids = array_map(fn (string $name) => (int)$this->fixtures->get($name)->getId(), $fixtures);
        sort($ids);
        return $ids;
    }

    /**
     * @return int[]|null
     */
    private function indexed(string $text): ?array
    {
        $ids = $this->objects->create(ProductSearch::class)->find($text);
        $ids === null || sort($ids);
        return $ids;
    }

    /**
     * What the grid of products shows for a text in its search box
     *
     * @return int[]
     */
    private function grid(string $text): array
    {
        // Magento keeps the words of a request in this object, and the next request has a new one
        $this->objects->removeSharedInstance(SearchCollection::class);
        $products = $this->objects->get(CollectionFactory::class)->create();
        $this->objects->create(AddFulltextFilterToCollection::class)->addFilter($products, 'fulltext', ['fulltext' => $text]);
        $ids = array_map('intval', array_values($products->getColumnValues('entity_id')));
        sort($ids);
        return $ids;
    }

    /**
     * @return int[]
     */
    private function shop(string $text): array
    {
        $this->objects->get(Executor::class)->forget();
        $found = $this->objects->create(QuickSearchByQuery::class)->execute($text);
        $ids = array_map(static fn ($product) => (int)$product->getId(), array_values($found->getItems()));
        self::assertSame(count($ids), $found->getSize(), 'the number of products has no hidden ones');
        return $ids;
    }

    public function testAdminFindsAllProductsAndCustomerOnlyVisibleOnes(): void
    {
        self::assertSame($this->ids('seen', 'variant', 'off', 'empty'), $this->indexed('quokka'));
        self::assertSame($this->ids('seen', 'variant', 'off', 'empty'), $this->grid('quokka'));
        self::assertSame($this->ids('seen'), $this->shop('quokka'));
        self::assertSame([], $this->shop('numbat'));
    }

    public function testAdminFindsByEveryKindOfText(): void
    {
        self::assertSame($this->ids('variant'), $this->indexed('blue quokka'), 'in any order');
        self::assertSame($this->ids('variant'), $this->indexed('PGH-JKT-XL-Blue'));
        self::assertSame($this->ids('seen', 'variant'), $this->indexed('pgh-jk'), 'the last word is only begun');
        self::assertSame($this->ids('variant'), $this->indexed('numbat wool'), 'a description without its tags');
        self::assertSame($this->ids('variant'), $this->indexed('wombatec'), 'the label of an option');
    }

    public function testMagentoSearchesWhatTheIndexDoesNotKnow(): void
    {
        self::assertNull($this->indexed('uokk'));
        self::assertSame($this->ids('seen', 'variant', 'off', 'empty'), $this->grid('uokk'));
        self::assertSame([], $this->grid('platypus'));
        self::assertNull($this->indexed('" & |'), 'nothing to search for');
    }

    public function testSettingSwitchesTheIndexOff(): void
    {
        $this->objects->get(MutableScopeConfigInterface::class)->setValue('catalog/search/postgres_admin_search', '0');
        self::assertNull($this->indexed('quokka'));
        self::assertSame($this->ids('seen', 'variant', 'off', 'empty'), $this->grid('quokka'));
    }

    public function testIndexThatWasMadeBeforeHiddenProductsIsNotUsedInTheAdmin(): void
    {
        $db = $this->objects->get(Db::class);
        $db->run(sprintf('UPDATE "%s" SET meta = meta - \'hidden\'', $db->tableName('pgsearch_index')));
        $this->objects->get(Store::class)->forget();
        self::assertNull($this->objects->create(ProductSearch::class, ['store' => $this->objects->create(Store::class)])->find('quokka'));
        self::assertSame($this->ids('seen'), $this->shop('quokka'));
        $this->objects->get(IndexerRegistry::class)->get('catalogsearch_fulltext')->reindexRow($this->ids('variant')[0]);
        self::assertSame($this->ids('seen'), $this->shop('quokka'));
    }

    public function testProductMovesBetweenHiddenAndVisible(): void
    {
        $products = $this->objects->create(ProductRepositoryInterface::class);
        $products->save($products->getById($this->ids('off')[0], true)->setStatus(Status::STATUS_ENABLED));
        self::assertContains($this->ids('off')[0], $this->shop('quokka'));
        self::assertSame($this->ids('seen', 'variant', 'off', 'empty'), $this->indexed('quokka'));

        $products->save($products->getById($this->ids('off')[0], true, null, true)->setStatus(Status::STATUS_DISABLED)->setName('Bilby hat'));
        self::assertSame($this->ids('seen'), $this->shop('quokka'));
        self::assertSame([], $this->shop('bilby'));
        self::assertSame($this->ids('off'), $this->indexed('bilby'));
    }

    public function testDeletedHiddenProductLeavesTheIndex(): void
    {
        $products = $this->objects->create(ProductRepositoryInterface::class);
        $registry = $this->objects->get(Registry::class);
        $registry->register('isSecureArea', true, true);
        $products->deleteById('PGH-HAT');
        $registry->unregister('isSecureArea');
        self::assertSame($this->ids('seen', 'variant', 'empty'), $this->indexed('quokka'));
    }

    /**
     * Magento leaves only the SKU of such a product in the index, so that customers do not find it by its name
     */
    public function testAdminFindsProductsThatAreOutOfStock(): void
    {
        self::assertSame($this->ids('empty'), $this->indexed('quokka scarf'));
        self::assertSame($this->ids('empty'), $this->indexed('PGH-SCARF'));
        self::assertNotContains($this->ids('empty')[0], $this->shop('quokka'));

        $stock = $this->objects->create(StockRegistryInterface::class);
        $stock->updateStockItemBySku('PGH-SCARF', $stock->getStockItemBySku('PGH-SCARF')->setQty(5)->setIsInStock(true));
        $this->objects->get(IndexerRegistry::class)->get('catalogsearch_fulltext')->reindexList($this->ids('empty'));
        self::assertContains($this->ids('empty')[0], $this->shop('quokka'));
        self::assertSame($this->ids('empty'), $this->indexed('quokka scarf'));
        self::assertSame(0, $this->hiddenRows('empty'), 'its words are in the index once');
    }

    private function hiddenRows(string $fixture): int
    {
        $db = $this->objects->get(Db::class);
        return array_sum(array_map(fn (array $index) => (int)$db->value(
            sprintf('SELECT count(*) FROM "%s" WHERE hidden AND id = ?', $index['text']),
            [-$this->ids($fixture)[0]]
        ), $this->objects->get(Store::class)->liveIndexes()));
    }

    public function testRankingLeavesHiddenProductsOut(): void
    {
        $db = $this->objects->get(Db::class);
        foreach ($this->objects->get(Store::class)->liveIndexes() as $index) {
            if (isset($index['meta']['bm25'])) {
                self::assertStringContainsString(
                    'NOT hidden',
                    (string)$db->value('SELECT indexdef FROM pg_indexes WHERE indexname = ?', [$index['meta']['bm25']])
                );
            }
            self::assertSame('0', (string)$db->value(sprintf(
                'SELECT count(*) FROM "%s" JOIN "%s" AS x USING (id) WHERE x.hidden',
                $index['table'],
                $index['text']
            )), 'no hidden product is in the table that pages are read from');
        }
    }
}
