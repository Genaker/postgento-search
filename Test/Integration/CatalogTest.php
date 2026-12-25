<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Integration;

use Genaker\PgSearch\Model\Query\Executor;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Test\Fixture\Category as CategoryFixture;
use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\Catalog\Test\Fixture\SelectAttribute as SelectAttributeFixture;
use Magento\CatalogSearch\Model\ResourceModel\Fulltext\Collection;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Setup\Declaration\Schema\UpToDateDeclarativeSchema;
use Magento\TestFramework\Catalog\Model\Layer\QuickSearchByQuery;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureStorage;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * Products go through Magento's own indexer, and pages read them through Magento's own collections
 */
#[
    DbIsolation(false),
    DataFixture(CategoryFixture::class, as: 'category'),
    DataFixture(
        SelectAttributeFixture::class,
        ['attribute_code' => 'pgs_color', 'is_filterable' => 1, 'is_filterable_in_search' => 1, 'options' => ['red', 'blue', 'none']],
        'color'
    ),
    DataFixture(
        ProductFixture::class,
        ['name' => 'Quokka jacket', 'sku' => 'PGS-01', 'price' => 50, 'category_ids' => ['$category.id$'],
            'custom_attributes' => [['attribute_code' => 'pgs_color', 'value' => '$color.red$']]],
        'jacket'
    ),
    DataFixture(
        ProductFixture::class,
        ['name' => 'Bag', 'sku' => 'PGS-02', 'price' => 10, 'category_ids' => ['$category.id$'],
            'custom_attributes' => [['attribute_code' => 'pgs_color', 'value' => '$color.red$'],
                ['attribute_code' => 'description', 'value' => 'Fits a quokka']]],
        'bag'
    ),
    DataFixture(
        ProductFixture::class,
        ['name' => 'Cap', 'sku' => 'PGS-03', 'price' => 20, 'category_ids' => ['$category.id$'],
            'custom_attributes' => [['attribute_code' => 'pgs_color', 'value' => '$color.blue$']]],
        'cap'
    ),
    DataFixture(ProductFixture::class, ['name' => 'Quokka off', 'status' => Status::STATUS_DISABLED], 'disabled'),
    DataFixture(ProductFixture::class, ['name' => 'Quokka part', 'visibility' => Visibility::VISIBILITY_NOT_VISIBLE], 'hidden'),
    DataFixture(
        ProductFixture::class,
        ['name' => 'Quokka in catalog', 'price' => 5, 'visibility' => Visibility::VISIBILITY_IN_CATALOG, 'category_ids' => ['$category.id$']],
        'catalogOnly'
    ),
]
class CatalogTest extends TestCase
{
    private ObjectManagerInterface $objects;
    private DataFixtureStorage $fixtures;

    protected function setUp(): void
    {
        $this->objects = Bootstrap::getObjectManager();
        $this->fixtures = DataFixtureStorageManager::getStorage();
        $this->objects->get(IndexerRegistry::class)->get('catalogsearch_fulltext')->reindexAll();
    }

    /**
     * @return int[]
     */
    private function ids(string ...$fixtures): array
    {
        return array_map(fn (string $name) => (int)$this->fixtures->get($name)->getId(), $fixtures);
    }

    /**
     * @return int[]
     */
    private function find(string $text): array
    {
        $this->objects->get(Executor::class)->forget();
        return $this->found($this->objects->create(QuickSearchByQuery::class)->execute($text));
    }

    private function category(): Collection
    {
        $this->objects->get(Executor::class)->forget();
        // The collection that the engine gives to category pages, see etc/di.xml
        $collection = $this->objects->create('elasticsearchCategoryCollectionFactory')->create();
        return $collection->addCategoryFilter($this->fixtures->get('category'))
            ->addAttributeToSelect('name')
            ->setVisibility([Visibility::VISIBILITY_IN_CATALOG, Visibility::VISIBILITY_BOTH]);
    }

    /**
     * @return int[]
     */
    private function found(Collection $collection): array
    {
        return array_map(static fn ($product) => (int)$product->getId(), array_values($collection->getItems()));
    }

    public function testSearchFindsOnlyWhatCustomersMaySee(): void
    {
        self::assertSame($this->ids('jacket', 'bag'), $this->find('quokka'), 'the name is worth more than the description');
        self::assertSame($this->ids('cap')[0], $this->find('PGS-03')[0], 'the exact article number is the first');
        self::assertSame([], $this->find('numbat'));
    }

    public function testChangedProductIsFoundWithoutAFullReindex(): void
    {
        $products = $this->objects->create(ProductRepositoryInterface::class);
        $products->save($products->getById($this->ids('cap')[0], true)->setName('Numbat cap'));
        self::assertSame($this->ids('cap'), $this->find('numbat'));
        $products->save($products->getById($this->ids('cap')[0], true, null, true)->setStatus(Status::STATUS_DISABLED));
        self::assertSame([], $this->find('numbat'));
        self::assertCount(3, $this->found($this->category()));
    }

    public function testCategoryIsSortedAndPaged(): void
    {
        $byPrice = fn (string $direction) => $this->category()->setOrder('price', $direction);
        self::assertSame($this->ids('catalogOnly', 'bag', 'cap', 'jacket'), $this->found($byPrice('ASC')));
        self::assertSame($this->ids('jacket', 'cap', 'bag', 'catalogOnly'), $this->found($byPrice('DESC')));
        self::assertSame($this->ids('bag', 'cap', 'catalogOnly', 'jacket'), $this->found($this->category()->setOrder('name', 'ASC')));
        $page = $byPrice('ASC')->setPageSize(3)->setCurPage(2);
        self::assertSame($this->ids('jacket'), $this->found($page));
        self::assertSame(4, $page->getSize());
    }

    public function testLayeredNavigation(): void
    {
        $color = $this->fixtures->get('color');
        $counts = $this->category()->getFacetedData('pgs_color');
        self::assertSame(
            [2, 1],
            [(int)$counts[$color->getData('red')]['count'], (int)$counts[$color->getData('blue')]['count']]
        );
        self::assertArrayNotHasKey($color->getData('none'), $counts);

        $red = $this->category()->addFieldToFilter('pgs_color', $color->getData('red'));
        self::assertEqualsCanonicalizing($this->ids('jacket', 'bag'), $this->found($red));
        $cheapRed = $this->category()->addFieldToFilter('pgs_color', $color->getData('red'))
            ->addFieldToFilter('price', ['from' => 5, 'to' => 20]);
        self::assertSame($this->ids('bag'), $this->found($cheapRed));
        self::assertSame(1, $cheapRed->getSize());
        self::assertNotEmpty($this->category()->getFacetedData('price'));
    }

    public function testSetupUpgradeLeavesTheSearchTablesAlone(): void
    {
        self::assertTrue($this->objects->create(UpToDateDeclarativeSchema::class)->isUpToDate());
    }
}
