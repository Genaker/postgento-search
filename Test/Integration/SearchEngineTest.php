<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Integration;

use Genaker\PgSearch\Model\Client;
use Genaker\PgSearch\Model\Db;
use Genaker\PgSearch\Model\Index\Store;
use Magento\TestFramework\Helper\Bootstrap;
use OpenSearch\Common\Exceptions\Missing404Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The search engine alone: documents and requests as Magento sends them to OpenSearch, answered from real tables
 *
 * @magentoDbIsolation disabled
 */
class SearchEngineTest extends TestCase
{
    protected const ALIAS = 'pgsearch_test_1';
    protected const FIRST = 'pgsearch_test_1_v1';
    protected const SECOND = 'pgsearch_test_1_v2';
    protected const MAPPING = [
        'name' => ['type' => 'text', 'copy_to' => ['_search'], 'fields' => ['sort_name' => ['type' => 'keyword']]],
        'description' => ['type' => 'text', 'copy_to' => ['_search']],
        'sku' => ['type' => 'keyword', 'copy_to' => ['_search']],
        'category_ids' => ['type' => 'integer'],
        'visibility' => ['type' => 'integer'],
        'brand' => ['type' => 'keyword'],
        'price_0_1' => ['type' => 'double'],
        'released' => ['type' => 'date'],
        'position_category_3' => ['type' => 'integer', 'index' => false],
    ];
    protected const DOCUMENTS = [
        1 => ['name' => 'Fleece Jacket', 'description' => 'Warm and soft', 'sku' => '24-MB01', 'category_ids' => [3, 4],
            'visibility' => 4, 'brand' => 'Aim', 'price_0_1' => 50.5, 'released' => '2000-10-30T00:00:00+00:00'],
        2 => ['name' => 'Water Bottle', 'description' => 'Goes with a jacket', 'sku' => '24-UG06', 'category_ids' => [5],
            'visibility' => 4, 'brand' => 'Zing', 'price_0_1' => 7, 'released' => '2001-01-01T00:00:00+00:00'],
        3 => ['name' => 'apple cap', 'description' => "It's 100% wool; a \"gift\" \\ {box}", 'sku' => 'CAP', 'category_ids' => [3],
            'visibility' => 4, 'brand' => 'Aim', 'price_0_1' => 12, 'position_category_3' => '-5'],
        4 => ['name' => 'Тепла куртка', 'description' => 'Зимова', 'sku' => 'UA-1', 'category_ids' => [3, 4],
            'visibility' => 1],
    ];

    protected Client $client;

    protected function setUp(): void
    {
        $this->client = Bootstrap::getObjectManager()->create(Client::class);
        $this->dropAll();
        $this->index(self::FIRST, self::DOCUMENTS);
        $this->client->updateAlias(self::ALIAS, self::FIRST);
    }

    protected function tearDown(): void
    {
        $this->dropAll();
    }

    protected function dropAll(): void
    {
        $this->client->deleteIndex(self::FIRST);
        $this->client->deleteIndex(self::SECOND);
    }

    protected function index(string $index, array $documents): void
    {
        if (!$this->client->indexExists($index)) {
            $this->client->createIndex(
                $index,
                ['settings' => ['analysis' => ['filter' => ['default_stemmer' => ['language' => 'english']]]]]
            );
            $this->client->addFieldsMapping(self::MAPPING, $index, 'document');
        }
        $body = [];
        foreach ($documents as $id => $document) {
            $body[] = ['index' => ['_id' => $id, '_index' => $index]];
            $body[] = $document;
        }
        $this->client->bulkQuery(['index' => $index, 'body' => $body]);
    }

    protected function search(array $query, array $body = []): array
    {
        return $this->client->query(['index' => self::ALIAS, 'body' => ['query' => $query] + $body]);
    }

    /**
     * @return int[] Ids in the order of the answer
     */
    protected function ids(array $query, array $body = []): array
    {
        return array_map('intval', array_column($this->search($query, $body)['hits']['hits'], '_id'));
    }

    protected static function words(string $text): array
    {
        return ['bool' => ['should' => [['match' => ['_search' => ['query' => $text, 'boost' => 2]]]], 'minimum_should_match' => 1]];
    }

    #[DataProvider('texts')]
    public function testWordsAreFound(string $text, array $expected): void
    {
        self::assertSame($expected, $this->ids(self::words($text)));
    }

    public static function texts(): array
    {
        return [
            'the name is worth no less than the description' => ['jacket', [1, 2]],
            'another form of the word' => ['jackets', [1, 2]],
            'an article number' => ['24-MB01', [1, 2]],
            'the last part of an article number' => ['mb01', [1]],
            'Cyrillic in any case' => ['КУРТКА', [4]],
            'without marks over the letters' => ['jäcket', [1, 2]],
            'no such word' => ['umbrella', []],
            'only signs' => ['"; % _ \\ --', []],
            'signs of the text query language' => ["cap & | ! ( ' :*", [3]],
        ];
    }

    #[DataProvider('filters')]
    public function testFilters(array $query, array $expected): void
    {
        self::assertSame($expected, $this->ids($query, ['sort' => [['_id' => ['order' => 'asc']]]]));
    }

    public static function filters(): array
    {
        return [
            'a category' => [['term' => ['category_ids' => 3]], [1, 3, 4]],
            'a value that no document has' => [['term' => ['category_ids' => 99]], []],
            'any of the values' => [['terms' => ['category_ids' => ['4', '5']]], [1, 2, 4]],
            'a text value outside layered navigation' => [['term' => ['brand' => 'Aim']], [1, 3]],
            'from and to' => [['range' => ['price_0_1' => ['gte' => 7, 'lt' => 50.5]]], [2, 3]],
            'exactly this price' => [['term' => ['price_0_1' => '50.50']], [1]],
            'one of the prices' => [['terms' => ['price_0_1' => [7, 12.0, 13]]], [2, 3]],
            'a position, which is kept only as a number' => [['term' => ['position_category_3' => -5]], [3]],
            'not a price' => [['term' => ['price_0_1' => 'cheap']], []],
            'dates from and to' => [['range' => ['released' => ['gte' => '2000-10-30T00:00:00Z', 'lte' => '2000-12-31T00:00:00Z']]], [1]],
            'a date and later' => [['range' => ['released' => ['gte' => '2000-10-31']]], [2]],
            'not a date' => [['range' => ['released' => ['gte' => 'yesterday']]], []],
            'the day that a customer typed' => [['match' => ['released' => ['query' => '2000-10-30T00:00:00+00:00']]], [1]],
            'both together' => [['bool' => ['must' => [
                ['term' => ['category_ids' => 3]], ['range' => ['price_0_1' => ['lte' => '50.5']]],
            ]]], [1, 3]],
            'all but' => [['bool' => ['must_not' => [['term' => ['category_ids' => 3]]]]], [2]],
            'ids' => [['ids' => ['values' => [4, 1, 100]]], [1, 4]],
            'a part of a word' => [['wildcard' => ['sku' => ['value' => '*mb0?']]], [1]],
            'a percent sign is only a sign' => [['wildcard' => ['description' => '*100% wool*']], [3]],
            'the beginning of a phrase' => [['match_phrase_prefix' => ['name' => ['query' => 'water bot']]], [2]],
            'words in another order are not the phrase' => [['match_phrase' => ['name' => ['query' => 'bottle water']]], []],
        ];
    }

    #[DataProvider('orders')]
    public function testOrderAndPages(array $body, array $expected): void
    {
        self::assertSame($expected, $this->ids(['match_all' => []], $body));
    }

    public static function orders(): array
    {
        $byPrice = [['price_0_1' => ['order' => 'desc']]];
        return [
            'by price, without a price last' => [['sort' => $byPrice], [1, 3, 2, 4]],
            'without a price last in the other direction too' => [['sort' => [['price_0_1' => ['order' => 'asc']]]], [2, 3, 1, 4]],
            'by date, without a date last' => [['sort' => [['released' => ['order' => 'desc']]]], [2, 1, 3, 4]],
            'the second page' => [['sort' => $byPrice, 'size' => 2, 'from' => 2], [2, 4]],
            'after the last page' => [['sort' => $byPrice, 'from' => 100], []],
        ];
    }

    /**
     * @magentoConfigFixture current_store general/locale/code uk_UA
     */
    public function testNamesAreSortedByTheAlphabetOfTheStore(): void
    {
        $this->client->deleteIndex(self::FIRST);
        $this->index(self::FIRST, self::DOCUMENTS);
        $this->client->updateAlias(self::ALIAS, self::FIRST);
        $byName = ['sort' => [['name.sort_name' => ['order' => 'asc']]]];
        self::assertSame([4, 3, 1, 2], $this->ids(['match_all' => []], $byName), 'A Ukrainian store lists its own letters first');

        // As in the alphabet, whatever the locale of the database is. By bytes "є", "і" and "ґ" would come after "я"
        $names = [11 => 'яблуко', 12 => 'ґанок', 13 => 'Дим', 14 => 'гора', 15 => 'єнот', 16 => 'ікра', 17 => 'йод', 18 => 'Éclair', 19 => 'eclairs'];
        $this->index(self::FIRST, array_map(static fn (string $name) => ['name' => $name, 'visibility' => 2], $names));
        self::assertSame(
            [14, 12, 13, 15, 16, 17, 11, 18, 19],
            $this->ids(['term' => ['visibility' => 2]], $byName)
        );
    }

    public function testCountsForLayeredNavigationAreTakenFromAllFoundDocuments(): void
    {
        $answer = $this->search(
            ['term' => ['visibility' => 4]],
            ['size' => 1, 'aggregations' => [
                'categories' => ['terms' => ['field' => 'category_ids', 'size' => 500]],
                'brands' => ['terms' => ['field' => 'brand', 'size' => 500]],
                'prices' => ['extended_stats' => ['field' => 'price_0_1']],
                'steps' => ['histogram' => ['field' => 'price_0_1', 'interval' => 10]],
            ]]
        );
        self::assertCount(1, $answer['hits']['hits']);
        self::assertSame(3, $answer['hits']['total']['value']);
        $counts = array_column($answer['aggregations']['categories']['buckets'], 'doc_count', 'key');
        ksort($counts);
        self::assertSame([3 => 2, 4 => 1, 5 => 1], $counts);
        self::assertSame(['Aim' => 2, 'Zing' => 1], array_column($answer['aggregations']['brands']['buckets'], 'doc_count', 'key'));
        $prices = $answer['aggregations']['prices'];
        self::assertSame([3, 7.0, 50.5], [$prices['count'], $prices['min'], $prices['max']]);
        self::assertEqualsWithDelta(69.5 / 3, $prices['avg'], 0.0001);
        self::assertEqualsWithDelta(19.435, $prices['std_deviation'], 0.001);
        self::assertSame(
            [[0.0, 1], [10.0, 1], [50.0, 1]],
            array_map(static fn (array $b) => [$b['key'], $b['doc_count']], $answer['aggregations']['steps']['buckets'])
        );
    }

    /**
     * There are two ways to count filter values, and the products of the index decide which one is faster
     */
    public function testCountsAreTheSameBothWays(): void
    {
        $store = Bootstrap::getObjectManager()->create(Store::class);
        $request = ['size' => 0, 'aggregations' => ['categories' => ['terms' => ['field' => 'category_ids', 'size' => 500]]]];
        self::assertFalse($store->resolve(self::FIRST)['meta']['sets'], 'Every product here has a set of its own');

        $alike = array_fill(1, 30, ['name' => 'Cap', 'category_ids' => [3, 4], 'visibility' => 4]);
        $this->index(self::SECOND, $alike + [31 => ['name' => 'Bag', 'category_ids' => [3], 'visibility' => 4]]);
        $this->client->updateAlias(self::ALIAS, self::SECOND, self::FIRST);
        self::assertTrue($store->resolve(self::SECOND)['meta']['sets']);
        $buckets = $this->search(['match_all' => []], $request)['aggregations']['categories']['buckets'];
        self::assertSame([['key' => 3, 'doc_count' => 31], ['key' => 4, 'doc_count' => 30]], $buckets);
        self::assertSame([31], $this->ids(['bool' => [
            'must' => [['term' => ['category_ids' => 3]]],
            'must_not' => [['term' => ['category_ids' => 4]]],
        ]]));

        // One product moves to another category, and one goes to a category that no product had
        $this->index(self::SECOND, [1 => ['name' => 'Cap', 'category_ids' => [3], 'visibility' => 4],
            2 => ['name' => 'Cap', 'category_ids' => [99], 'visibility' => 4]]);
        self::assertSame([2], $this->ids(['term' => ['category_ids' => 99]]));
        $buckets = $this->search(['match_all' => []], $request)['aggregations']['categories']['buckets'];
        self::assertSame([3 => 30, 4 => 28, 99 => 1], array_column($buckets, 'doc_count', 'key'));
    }

    /**
     * A shop with thousands of categories has a position field for each, more than a table can have columns
     */
    public function testMoreFieldsThanColumns(): void
    {
        $fields = array_map(static fn (int $id) => 'position_category_' . $id, range(1001, 2100));
        $this->client->addFieldsMapping(array_fill_keys($fields, ['type' => 'integer', 'index' => false]), self::FIRST, 'document');
        $product = ['category_ids' => [3], 'visibility' => 2, 'price_0_1' => 5];
        $this->index(self::FIRST, [
            21 => ['name' => 'Second'] + $product + array_fill_keys($fields, 2),
            22 => ['name' => 'First'] + $product + array_fill_keys($fields, 1),
        ]);
        foreach (['position_category_1001', 'position_category_2100', 'name.sort_name'] as $field) {
            self::assertSame([22, 21], $this->ids(['term' => ['visibility' => 2]], ['sort' => [[$field => ['order' => 'asc']]]]), $field);
        }
        // The products from before have no such positions
        self::assertCount(5, $this->ids(['terms' => ['visibility' => [2, 4]]], ['sort' => [['position_category_2100' => ['order' => 'asc']]]]));

        $this->index(self::FIRST, [21 => ['name' => 'Second'] + $product]);
        self::assertSame(
            [22, 21],
            $this->ids(['term' => ['visibility' => 2]], ['sort' => [['position_category_1001' => ['order' => 'desc']]]]),
            'A saved product keeps nothing of what it had before'
        );
    }

    public function testOnlyTheCategoriesThatMagentoAsksForAreCounted(): void
    {
        $answer = $this->search(['match_all' => []], ['size' => 0, 'aggregations' => [
            'children' => ['terms' => ['field' => 'category_ids', 'size' => 1, 'include' => ['4', 5, 99]]],
            'none' => ['terms' => ['field' => 'category_ids', 'size' => 500, 'include' => []]],
        ]]);
        self::assertSame([['key' => 4, 'doc_count' => 2]], $answer['aggregations']['children']['buckets']);
        self::assertSame([], $answer['aggregations']['none']['buckets']);
    }

    public function testNewFieldOfAnIndexThatIsGoneIsNotLostInSilence(): void
    {
        $this->client->addFieldsMapping(['size' => ['type' => 'integer']], self::FIRST, 'document');
        self::assertArrayHasKey('size', $this->client->getMapping(['index' => self::FIRST])[self::FIRST]['mappings']['properties']);
        $this->expectException(Missing404Exception::class);
        $this->client->addFieldsMapping(['size' => ['type' => 'integer']], self::SECOND, 'document');
    }

    public function testCustomerTextCannotChangeTheStatement(): void
    {
        self::assertSame([], $this->ids(self::words("'); DROP TABLE pgsearch_index; --")));
        self::assertSame([], $this->ids(['term' => ['brand' => "Aim' OR '1'='1"]]));
        self::assertTrue($this->client->indexExists(self::FIRST));
    }

    public function testSavedAgainAndDeletedDocuments(): void
    {
        self::assertSame([3], $this->ids(self::words('cap')));
        $this->index(self::FIRST, [3 => ['name' => 'Umbrella', 'visibility' => 4]]);
        self::assertSame([], $this->ids(self::words('cap')), 'the old words are gone');
        self::assertSame([3], $this->ids(self::words('umbrella')));

        $this->client->bulkQuery(['index' => self::FIRST, 'body' => [['delete' => ['_id' => 3, '_index' => self::FIRST]]]]);
        self::assertSame([], $this->ids(self::words('umbrella')));
        self::assertSame(3, $this->search(['match_all' => []])['hits']['total']['value']);
    }

    public function testShopSearchesTheOldIndexUntilTheNewOneIsReady(): void
    {
        $this->index(self::SECOND, [9 => ['name' => 'Umbrella', 'visibility' => 4]]);
        self::assertSame([], $this->ids(self::words('umbrella')));

        $this->client->updateAlias(self::ALIAS, self::SECOND, self::FIRST);
        $this->client->deleteIndex(self::FIRST);
        self::assertSame([9], $this->ids(self::words('umbrella')));
        self::assertSame([self::SECOND], array_keys($this->client->getAlias(self::ALIAS)));
        self::assertSame([], $this->tables(self::FIRST), 'no table of the old index is left');
    }

    /**
     * Another process, for example a web request that began before the reindex, still knows the old tables
     */
    public function testSearchThatBeganBeforeTheReindexFindsTheNewTables(): void
    {
        $webRequest = Bootstrap::getObjectManager()->create(
            Client::class,
            ['store' => $store = Bootstrap::getObjectManager()->create(Store::class),
                'executor' => Bootstrap::getObjectManager()->create(\Genaker\PgSearch\Model\Query\Executor::class, ['store' => $store])]
        );
        $request = ['index' => self::ALIAS, 'body' => ['query' => self::words('jacket')]];
        self::assertSame(2, $webRequest->query($request)['hits']['total']['value']);
        $this->index(self::SECOND, [9 => ['name' => 'Jacket', 'visibility' => 4]]);
        $this->client->updateAlias(self::ALIAS, self::SECOND, self::FIRST);
        $this->client->deleteIndex(self::FIRST);
        $request['body']['size'] = 5;
        self::assertSame(['9'], array_column($webRequest->query($request)['hits']['hits'], '_id'));
    }

    public function testIndexOfADeletedStoreIsNotLive(): void
    {
        $store = Bootstrap::getObjectManager()->create(Store::class);
        self::assertContains(self::FIRST, array_column($store->liveIndexes(), 'name'));
        $this->client->updateAlias('pgsearch_test_999', self::FIRST, self::FIRST);
        self::assertNotContains(self::FIRST, array_column(Bootstrap::getObjectManager()->create(Store::class)->liveIndexes(), 'name'));
    }

    public function testIndexThatDoesNotExistIsAnEmptyAnswer(): void
    {
        $answer = $this->client->query(['index' => 'no_such_index', 'body' => ['query' => ['match_all' => []]]]);
        self::assertSame(0, $answer['hits']['total']['value']);
        self::assertSame([], $answer['hits']['hits']);
        self::assertFalse($this->client->existsAlias('no_such_index'));
        self::assertTrue($this->client->isEmptyIndex('no_such_index'));
        self::assertFalse($this->client->isEmptyIndex(self::FIRST));
    }

    public function testBrokenTextsAreSaved(): void
    {
        $this->index(self::FIRST, [7 => ['name' => "Zebra\0 \xC3\x28 shirt", 'description' => str_repeat('long ', 50000), 'visibility' => 4]]);
        self::assertSame([7], $this->ids(self::words('shirt')));
    }

    private function tables(string $index): array
    {
        $db = Bootstrap::getObjectManager()->get(Db::class);
        return array_column($db->rows('SELECT relname FROM pg_class WHERE relname LIKE ?', ['pgsearch_' . $index . '%']), 0);
    }
}
