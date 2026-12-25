<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Integration;

use Genaker\PgSearch\Api\SimilarProductsInterface;
use Genaker\PgSearch\Cron\Vectorize;
use Genaker\PgSearch\Model\Client;
use Genaker\PgSearch\Model\Index\Store;
use Genaker\PgSearch\Model\Links\Generator;
use Genaker\PgSearch\Plugin\VectorCopy;
use Magento\AdvancedSearch\Model\Client\ClientInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DbIsolation;

/**
 * The shop searches in OpenSearch, and vectors of products are still kept in Postgres. The calls are the ones Magento
 * makes to its OpenSearch client during a full reindex, so no OpenSearch is needed here.
 */
#[
    DbIsolation(false),
    DataFixture(ProductFixture::class, ['name' => 'Fleece jacket', 'price' => 50], 'jacket'),
    DataFixture(ProductFixture::class, ['name' => 'Warm hoodie', 'price' => 60], 'hoodie'),
    DataFixture(ProductFixture::class, ['name' => 'Water bottle', 'price' => 10], 'bottle'),
]
class VectorCopyTest extends VectorTestCase
{
    private const STORE = 1;
    private const ALIAS = 'pgs_copy_test_' . self::STORE;
    private const MAPPING = [
        'name' => ['type' => 'text', 'copy_to' => ['_search']],
        'category_ids' => ['type' => 'integer'],
        'visibility' => ['type' => 'integer'],
        'price_0_1' => ['type' => 'double'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setting('engine', 'opensearch');
    }

    protected function tearDown(): void
    {
        if (isset($this->ai)) {
            $this->objects->create(Generator::class)->clear();
            foreach (['_v1', '_v2'] as $version) {
                $this->objects->create(Client::class)->deleteIndex(self::ALIAS . $version);
            }
        }
        parent::tearDown();
    }

    private function openSearchReindex(string $version = '_v1', string $old = ''): void
    {
        $openSearch = $this->createStub(ClientInterface::class);
        $copy = $this->objects->create(VectorCopy::class);
        $index = self::ALIAS . $version;
        $copy->afterCreateIndex($openSearch, null, $index, ['settings' => []]);
        $copy->afterAddFieldsMapping($openSearch, null, self::MAPPING, $index, 'document');
        $body = [];
        foreach (['jacket' => 50, 'hoodie' => 60, 'bottle' => 10] as $name => $price) {
            $body[] = ['index' => ['_id' => $this->id($name), '_index' => $index]];
            $body[] = ['name' => $this->fixtures->get($name)->getName(), 'category_ids' => [2], 'visibility' => 4,
                'price_0_1' => $price];
        }
        self::assertSame(['errors' => false], $copy->afterBulkQuery($openSearch, ['errors' => false], ['index' => $index, 'body' => $body]));
        $copy->afterUpdateAlias($openSearch, null, self::ALIAS, $index);
        if ($old !== '') {
            $copy->afterDeleteIndex($openSearch, null, self::ALIAS . $old);
        }
    }

    private function similar(): SimilarProductsInterface
    {
        return $this->objects->create(SimilarProductsInterface::class);
    }

    public function testNothingIsCopiedOrSentWithoutVectors(): void
    {
        // The search by meaning alone does not count: OpenSearch does the searching now
        $this->setting('vector_enabled', '1');
        $this->openSearchReindex();
        self::assertFalse($this->objects->create(Store::class)->exists(self::ALIAS . '_v1'));
        $this->objects->create(Vectorize::class)->execute();
        self::assertSame([], $this->ai->requests);
        self::assertSame([], $this->similar()->toText('cold outside', self::STORE));
        self::assertSame([], $this->ai->queries);
    }

    public function testVectorsForOtherModules(): void
    {
        $this->setting('vector_products', '1');
        $this->openSearchReindex();
        $this->objects->create(Vectorize::class)->execute();
        self::assertSame(3, $this->vectorCount());

        $found = $this->similar()->toText('What is good when it is cold outside?', self::STORE);
        self::assertEqualsCanonicalizing([$this->id('jacket'), $this->id('hoodie')], array_keys($found));
        self::assertGreaterThan(0.5, min($found));
        self::assertLessThanOrEqual(1.0001, max($found));
        self::assertCount(1, $this->similar()->toText('What is good when it is cold outside?', self::STORE, 1));
        self::assertCount(1, $this->ai->queries, 'the same question is asked once');

        self::assertSame([$this->id('hoodie')], array_keys($this->similar()->toProduct($this->id('jacket'), self::STORE)));
        self::assertSame([], $this->similar()->toProduct(999999, self::STORE));
        self::assertSame([], $this->similar()->toText('cold', 999), 'no such store');
        self::assertSame([], $this->similar()->toText('  ', self::STORE));
    }

    public function testCopyHasNoIndexesForTheSearch(): void
    {
        $this->setting('vector_products', '1');
        $this->openSearchReindex();
        $index = $this->objects->create(Store::class)->liveIndexes()[self::STORE];
        self::assertSame(self::ALIAS . '_v1', $index['name']);
        self::assertSame(
            [['', '', '{}']],
            $this->db->rows(sprintf('SELECT DISTINCT body, fts::text, terms::text FROM "%s"', $index['text']))
        );
        $kinds = $this->db->rows(
            "SELECT DISTINCT am.amname FROM pg_index AS i JOIN pg_class AS c ON c.oid = i.indexrelid"
            . ' JOIN pg_am AS am ON am.oid = c.relam WHERE i.indrelid IN (to_regclass(?), to_regclass(?))',
            [$index['table'], $index['text']]
        );
        self::assertSame([['btree']], $kinds);
    }

    public function testLinksWorkWithOpenSearch(): void
    {
        $this->setting('links_enabled', '1');
        $this->openSearchReindex();
        $this->vectorize();
        $this->objects->create(Generator::class)->run();
        $jacket = $this->objects->create(ProductRepositoryInterface::class)->getById($this->id('jacket'), false, null, true);
        self::assertSame([$this->id('hoodie')], array_map('intval', $jacket->getUpSellProductIds()));
    }

    public function testNextReindexTakesThePlaceOfTheOneBefore(): void
    {
        $this->setting('vector_products', '1');
        $this->openSearchReindex();
        $this->vectorize();
        $this->ai->requests = [];
        $this->openSearchReindex('_v2', '_v1');
        $store = $this->objects->create(Store::class);
        self::assertFalse($store->exists(self::ALIAS . '_v1'));
        self::assertSame(self::ALIAS . '_v2', $store->liveIndexes()[self::STORE]['name']);
        self::assertSame(0, $this->vectorize());
        self::assertSame([], $this->ai->requests, 'the same texts need no new vectors');
    }
}
