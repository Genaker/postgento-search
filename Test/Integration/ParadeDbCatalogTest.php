<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Integration;

use Genaker\PgSearch\Model\Admin\ProductSearch;
use Genaker\PgSearch\Model\Client;
use Genaker\PgSearch\Model\Index\HiddenProducts;
use Genaker\PgSearch\Model\Index\ParadeDb;
use Genaker\PgSearch\Model\Query\Executor;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Test\Fixture\Category as CategoryFixture;
use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\Catalog\Test\Fixture\SelectAttribute as SelectAttributeFixture;
use Magento\CatalogSearch\Model\ResourceModel\Fulltext\Collection;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Catalog\Model\Layer\QuickSearchByQuery;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureStorage;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * Magento with a search database of its own that has ParadeDB: its own indexer fills the search database, and its
 * own collections read the search page and the category page from there
 */
#[
    DbIsolation(false),
    DataFixture(CategoryFixture::class, as: 'category'),
    DataFixture(
        SelectAttributeFixture::class,
        ['attribute_code' => 'pdb_color', 'is_filterable' => 1, 'is_filterable_in_search' => 1, 'options' => ['red', 'blue']],
        'color'
    ),
    DataFixture(
        ProductFixture::class,
        ['name' => 'Quokka jacket', 'sku' => 'PDB-01', 'price' => 50, 'category_ids' => ['$category.id$'],
            'custom_attributes' => [['attribute_code' => 'pdb_color', 'value' => '$color.red$']]],
        'jacket'
    ),
    DataFixture(
        ProductFixture::class,
        ['name' => 'Bag', 'sku' => 'PDB-02', 'price' => 10, 'category_ids' => ['$category.id$'],
            'custom_attributes' => [['attribute_code' => 'description', 'value' => 'Fits a quokka'],
                ['attribute_code' => 'pdb_color', 'value' => '$color.blue$']]],
        'bag'
    ),
    DataFixture(
        ProductFixture::class,
        ['name' => 'Cap', 'sku' => 'PDB-03', 'price' => 20, 'category_ids' => ['$category.id$'],
            'custom_attributes' => [['attribute_code' => 'pdb_color', 'value' => '$color.blue$']]],
        'cap'
    ),
]
class ParadeDbCatalogTest extends TestCase
{
    use ParadeDbDatabase;

    private ObjectManagerInterface $objects;
    private DataFixtureStorage $fixtures;

    /** @var string[] Indexes that were in the search database before the test */
    private array $kept = [];

    protected function setUp(): void
    {
        $this->enterParadeDb();
        $this->forgetObjects(true);
        $this->objects = Bootstrap::getObjectManager();
        $this->fixtures = DataFixtureStorageManager::getStorage();
        $this->kept = $this->indexes();
        $this->objects->get(IndexerRegistry::class)->get('catalogsearch_fulltext')->reindexAll();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->objects)) {
                $client = $this->objects->create(Client::class);
                foreach (array_diff($this->indexes(), $this->kept) as $index) {
                    $client->deleteIndex($index);
                }
            }
        } finally {
            $this->leaveParadeDb();
            $this->forgetObjects(true);
        }
    }

    /**
     * @return string[]
     */
    private function indexes(): array
    {
        if (!$this->db()->value('SELECT to_regclass(?)', [$this->db()->tableName('pgsearch_index')])) {
            return [];
        }
        return array_column(
            $this->db()->rows(sprintf('SELECT name FROM "%s"', $this->db()->tableName('pgsearch_index'))),
            0
        );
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
        return $this->found($this->page($text));
    }

    /**
     * A search page as in a request of its own: Magento keeps the filters of a page in objects that live as long
     * as the request does
     */
    private function page(string $text, string $sortBy = 'relevance', string $direction = 'desc'): Collection
    {
        $this->forgetObjects(true);
        return $this->objects->create(QuickSearchByQuery::class)->execute($text, $sortBy, $direction);
    }

    /**
     * @return int[]
     */
    private function found(Collection $collection): array
    {
        return array_map(static fn ($product) => (int)$product->getId(), array_values($collection->getItems()));
    }

    public function testIndexerFillsTheSearchDatabaseAndParadeDbRanksIt(): void
    {
        $made = array_values(array_diff($this->indexes(), $this->kept));
        self::assertNotEmpty($made, 'Magento\'s indexer made its index in the search database');
        $ranked = $this->db()->rows(
            sprintf('SELECT name, meta FROM "%s" WHERE name = ANY(?::text[])', $this->db()->tableName('pgsearch_index')),
            [$this->db()->arrayLiteral($made)]
        );
        self::assertCount(count($made), $ranked);
        foreach ($ranked as [$name, $meta]) {
            self::assertSame(ParadeDb::NAME, json_decode((string)$meta, true)['ranking'], $name);
        }
    }

    public function testSearchPageFindsProducts(): void
    {
        self::assertSame($this->ids('jacket', 'bag'), $this->find('quokka'), 'the name is worth more than the description');
        self::assertSame($this->ids('cap')[0], $this->find('PDB-03')[0], 'the exact article number is the first');
        self::assertSame([], $this->find('numbat'));
    }

    public function testSearchPageForgivesATypo(): void
    {
        self::assertSame($this->ids('jacket', 'bag'), $this->find('quoka'));
        self::assertSame($this->ids('jacket', 'bag'), $this->find('quoka jaket'), 'the product with both words is the first');
    }

    public function testCategoryPageIsSortedAndPaged(): void
    {
        $this->objects->get(Executor::class)->forget();
        // The collection that the engine gives to category pages, see etc/di.xml
        $page = $this->objects->create('elasticsearchCategoryCollectionFactory')->create()
            ->addCategoryFilter($this->fixtures->get('category'))
            ->setVisibility([Visibility::VISIBILITY_IN_CATALOG, Visibility::VISIBILITY_BOTH])
            ->setOrder('price', 'ASC')
            ->setPageSize(2);
        self::assertSame($this->ids('bag', 'cap'), $this->found($page));
        self::assertSame(3, $page->getSize());
    }

    public function testSearchPageWithATypoHasFiltersAndTheirCounts(): void
    {
        $color = $this->fixtures->get('color');
        [$red, $blue] = [$color->getData('red'), $color->getData('blue')];
        $counts = $this->page('quoka')->getFacetedData('pdb_color');
        self::assertSame([1, 1], [(int)$counts[$red]['count'], (int)$counts[$blue]['count']], 'the cap is not counted');
        self::assertNotEmpty($this->page('quoka')->getFacetedData('price'));

        self::assertSame($this->ids('bag'), $this->found($this->page('quoka')->addFieldToFilter('pdb_color', $blue)));
        $cheap = $this->page('quoka')->addFieldToFilter('price', ['from' => 5, 'to' => 20]);
        self::assertSame($this->ids('bag'), $this->found($cheap));
        self::assertSame(1, $cheap->getSize());
        self::assertSame($this->ids('bag', 'jacket'), $this->found($this->page('quoka', 'price', 'asc')));
    }

    public function testShopThatSearchesForAllTheWordsDoesSoWithTyposToo(): void
    {
        // Magento's own setting "Minimum Terms to Match" of the search engine
        $this->objects->get(MutableScopeConfigInterface::class)
            ->setValue('catalog/search/postgres_minimum_should_match', '100%', ScopeInterface::SCOPE_STORE, 'default');
        self::assertSame($this->ids('jacket'), $this->find('quokka jacket'));
        self::assertSame($this->ids('jacket'), $this->find('quoka jaket'));
        self::assertSame([], $this->find('quoka cap'), 'no product has both words');
    }

    public function testAdminFindsProductsThatParadeDbKeepsFromCustomers(): void
    {
        $products = $this->objects->get(ProductRepositoryInterface::class);
        $hidden = $products->get('PDB-03', true, 0, true);
        $hidden->setVisibility(Visibility::VISIBILITY_NOT_VISIBLE)->setName('Quokka cap');
        $products->save($hidden);

        // The indexer of Magento keeps the plugin that it began with, and so the database of an earlier test
        $this->objects->create(HiddenProducts::class)->update((int)$this->objects->get(StoreManagerInterface::class)->getStore()->getId(), $this->ids('cap'));

        self::assertSame($this->ids('jacket', 'bag'), $this->find('quokka'));
        self::assertSame($this->ids('jacket', 'bag'), $this->find('quoka'));
        $found = $this->objects->create(ProductSearch::class)->find('quokka cap');
        self::assertSame($this->ids('cap'), $found);
    }
}
