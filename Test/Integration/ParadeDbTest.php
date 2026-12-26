<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Integration;

use Genaker\PgSearch\Model\Index\Ranking;
use Genaker\PgSearch\Model\Client;
use Genaker\PgSearch\Model\Index\ParadeDb;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Genaker\PgSearch\Model\Vector\Nearest;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The search engine with a search database of its own that has ParadeDB, which it finds by itself: every test of the
 * engine is repeated there, and then what only ParadeDB does.
 *
 * @magentoDbIsolation disabled
 */
class ParadeDbTest extends SearchEngineTest
{
    use ParadeDbDatabase;

    protected function setUp(): void
    {
        $this->enterParadeDb();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->client)) {
                parent::tearDown();
            }
        } finally {
            $this->leaveParadeDb();
        }
    }

    /**
     * As in a new request: nothing of this module is in memory
     *
     * @param array<string, string> $settings Name of a setting under catalog/search => its value
     */
    private function fresh(array $settings = []): void
    {
        $this->forgetObjects();
        foreach ($settings as $name => $value) {
            Bootstrap::getObjectManager()->get(MutableScopeConfigInterface::class)
                ->setValue('catalog/search/' . $name, $value);
        }
        $this->client = Bootstrap::getObjectManager()->create(Client::class);
    }

    private function meta(string $index): array
    {
        return (array)json_decode((string)$this->db()->value(
            sprintf('SELECT meta FROM "%s" WHERE name = ?', $this->db()->tableName('pgsearch_index')),
            [$index]
        ), true);
    }

    public function testIndexIsInTheSearchDatabaseAndParadeDbRanksIt(): void
    {
        self::assertSame(['search'], $this->db()->connectionNames());
        $definition = (string)$this->db()->value(
            "SELECT indexdef FROM pg_indexes WHERE tablename LIKE ? AND indexdef LIKE '%pdb.simple%'",
            ['%' . self::FIRST . '%']
        );
        self::assertStringContainsString("stemmer=english", $definition);
        $meta = json_decode((string)$this->db()->value(
            sprintf('SELECT meta FROM "%s" WHERE name = ?', $this->db()->tableName('pgsearch_index')),
            [self::FIRST]
        ), true);
        self::assertSame(ParadeDb::NAME, $meta['ranking']);
        self::assertFalse($meta['body']);
        self::assertNotEmpty($meta['bm25']);
        $main = Bootstrap::getObjectManager()->get(ResourceConnection::class)->getConnection();
        self::assertEmpty(
            $main->fetchOne('SELECT to_regclass(?)', [$this->db()->tableName('pgsearch_' . self::FIRST)]),
            'The tables of the search are not in the database of the shop'
        );
    }

    public function testWordInTheNameIsWorthMoreThanManyInTheDescription(): void
    {
        $this->index(self::FIRST, [
            5 => ['name' => 'Travel mug', 'description' => 'A jacket for a mug: a jacket that keeps tea warm, jacket, jacket',
                'sku' => 'MUG', 'category_ids' => [5], 'visibility' => 4],
        ]);
        self::assertSame(1, $this->ids(self::words('jacket'))[0]);
        self::assertContains(5, $this->ids(self::words('jacket')));
    }

    #[DataProvider('typos')]
    public function testTypoIsForgivenWhenNothingElseIsFound(string $text, array $expected): void
    {
        $answer = $this->search(self::words($text));
        self::assertSame($expected, array_map('intval', array_column($answer['hits']['hits'], '_id')));
        self::assertSame(count($expected), $answer['hits']['total']['value']);
    }

    public static function typos(): array
    {
        return [
            'a missing letter' => ['jaket', [1, 2]],
            'a wrong letter' => ['jackat', [1, 2]],
            'an extra letter and another form of the word' => ['jackkets', [1, 2]],
            'two words, one of them wrong' => ['fleace botle', [1, 2]],
            'not only Latin letters' => ['курткa зимовий', [4]],
            'a short word is not guessed' => ['cup', []],
            'an article number is not guessed' => ['MB02', []],
            'nothing like it' => ['umbrella', []],
        ];
    }

    public function testLongWordMayHaveTwoWrongLettersAndAShorterOneOnlyOne(): void
    {
        $this->index(self::FIRST, [
            5 => ['name' => 'Waterproof backpack', 'sku' => 'BP-5', 'category_ids' => [5], 'visibility' => 4],
        ]);
        // Ten letters: one extra and one missing
        self::assertSame([5], $this->ids(self::words('watterprof')));
        // Seven letters, also two away from "backpack": too far for a word of this length
        self::assertSame([], $this->ids(self::words('bokpack')));
        self::assertSame([5], $this->ids(self::words('backpak')));
    }

    #[DataProvider('allWords')]
    public function testSearchForAllTheWordsStaysOneWithTypos(array $mode): void
    {
        $this->index(self::FIRST, [
            5 => ['name' => 'Battle fleece', 'sku' => 'BF-5', 'category_ids' => [5], 'visibility' => 4],
        ]);
        $all = static function (string $text) use ($mode): array {
            $query = self::words($text);
            $query['bool']['should'][0]['match']['_search'] += $mode;
            return $query;
        };
        self::assertSame([1], $this->ids($all('fleace jaket')), 'both words are in the fleece jacket only');
        // "fleece" and "bottle" are in the catalog, in different products: there is no typo, so "battle", which is
        // one letter from "bottle", is not taken for it
        self::assertSame([], $this->ids($all('fleece bottle')));
        // "bettle" is in no product, and "fleece" stays as it is typed
        self::assertSame([5], $this->ids($all('fleece bettle')));
        self::assertSame([], $this->ids($all('fleece botle')), 'the bottle is not a fleece');
    }

    public static function allWords(): array
    {
        return [
            'Minimum Terms to Match of 100%, as Magento sends it' => [['minimum_should_match' => '100%']],
            'the operator of OpenSearch' => [['operator' => 'and']],
        ];
    }

    public function testKnownWordIsNotGuessedNextToAWordWithATypo(): void
    {
        $this->index(self::FIRST, [
            5 => ['name' => 'Wafer biscuit', 'sku' => 'WB-5', 'category_ids' => [5], 'visibility' => 4],
        ]);
        // Any word: "water" is in the catalog but outside category 3, "jaket" is in no product. Only "jaket" may
        // differ, so the wafer, one letter from "water", is not found
        $query = self::words('water jaket');
        $query['bool']['must'] = [['term' => ['category_ids' => 3]]];
        self::assertSame([1], $this->ids($query));
        $query['bool']['must'] = [['term' => ['category_ids' => 5]]];
        self::assertSame([2], $this->ids($query), 'the bottle has "water" and "jacket"; the wafer has neither');
    }

    public function testWordThatAFilterLeavesWithoutProductsIsNotATypo(): void
    {
        $this->index(self::FIRST, [
            5 => ['name' => 'Battle helmet', 'sku' => 'BH-5', 'category_ids' => [3], 'visibility' => 4],
        ]);
        // The bottle is in category 5 only; "battle" is one letter from it and is in category 3
        $query = self::words('bottle');
        $query['bool']['must'] = [['term' => ['category_ids' => 3]]];
        $answer = $this->search($query);
        self::assertSame([], array_column($answer['hits']['hits'], '_id'));
        self::assertSame(0, $answer['hits']['total']['value']);
        // With a typo the word is in no product, so the nearest words are taken, under the same filter:
        // "bettle" is one letter from "bottle" and from "battle"
        $query = self::words('bettle');
        $query['bool']['must'] = [['term' => ['category_ids' => 3]]];
        self::assertSame([5], $this->ids($query));
    }

    public function testTypoDoesNotWidenASearchThatFindsProducts(): void
    {
        self::assertSame([3], $this->ids(self::words('cap botle')));
    }

    public function testFiltersCountsAndPagesWorkWithTypos(): void
    {
        $query = self::words('jaket');
        $query['bool']['must'] = [['term' => ['category_ids' => 5]]];
        self::assertSame([2], $this->ids($query));

        $answer = $this->search(self::words('jaket'), [
            'size' => 1,
            'from' => 1,
            'aggregations' => ['brand_bucket' => ['terms' => ['field' => 'brand', 'size' => 10]]],
        ]);
        self::assertSame(['2'], array_column($answer['hits']['hits'], '_id'));
        self::assertSame(2, $answer['hits']['total']['value']);
        $counts = array_column($answer['aggregations']['brand_bucket']['buckets'], 'doc_count', 'key');
        ksort($counts);
        self::assertSame(['Aim' => 1, 'Zing' => 1], $counts);
    }

    public function testTyposCanBeSwitchedOff(): void
    {
        Bootstrap::getObjectManager()->get(MutableScopeConfigInterface::class)
            ->setValue('catalog/search/postgres_typos', '0');
        self::assertSame([], $this->ids(self::words('jaket')));
    }

    public function testDeletedAndChangedProductsFollow(): void
    {
        $this->client->bulkQuery(['index' => self::FIRST, 'body' => [['delete' => ['_id' => 1, '_index' => self::FIRST]]]]);
        $this->index(self::FIRST, [3 => ['name' => 'Rain jacket'] + self::DOCUMENTS[3]]);
        self::assertSame([3, 2], $this->ids(self::words('jacket')));
        self::assertSame([3, 2], $this->ids(self::words('jaket')));
    }

    public function testBuiltInRankingCanBeKeptWhereParadeDbIsInstalled(): void
    {
        $this->dropAll();
        $this->forgetObjects();
        Bootstrap::getObjectManager()->get(MutableScopeConfigInterface::class)->setValue(Ranking::PATH, Ranking::BUILT_IN);
        $this->client = Bootstrap::getObjectManager()->create(Client::class);
        $this->index(self::FIRST, self::DOCUMENTS);
        $this->client->updateAlias(self::ALIAS, self::FIRST);
        $meta = json_decode((string)$this->db()->value(
            sprintf('SELECT meta FROM "%s" WHERE name = ?', $this->db()->tableName('pgsearch_index')),
            [self::FIRST]
        ), true);
        self::assertSame('', $meta['ranking']);
        self::assertSame([1, 2], $this->ids(self::words('jacket')));
        self::assertSame([], $this->ids(self::words('jaket')));
    }

    public function testSearchDoesNotAskTheDatabaseWhatIsInstalled(): void
    {
        // As in a new request: nothing of this module is in memory, the index exists
        $this->forgetObjects();
        $this->client = Bootstrap::getObjectManager()->create(Client::class);
        self::assertSame([1, 2], $this->ids(self::words('jacket')));
        self::assertSame([1, 2], $this->ids(self::words('jaket')));
        $ranking = Bootstrap::getObjectManager()->get(Ranking::class);
        self::assertNull(
            (new \ReflectionProperty(Ranking::class, 'engine'))->getValue($ranking),
            'The extensions are looked up when an index is created, not when it is searched'
        );
    }

    public function testIndexKeepsItsRankingUntilItIsRebuilt(): void
    {
        // The index of setUp() is ranked by ParadeDB; the setting changes afterwards
        $this->forgetObjects();
        Bootstrap::getObjectManager()->get(MutableScopeConfigInterface::class)->setValue(Ranking::PATH, Ranking::BUILT_IN);
        $this->client = Bootstrap::getObjectManager()->create(Client::class);
        self::assertSame([1, 2], $this->ids(self::words('jaket')), 'the index made earlier is still ranked by ParadeDB');
    }

    public function testEveryLanguageThatTheModuleNamesIsAcceptedByThisParadeDb(): void
    {
        $paradeDb = new ParadeDb();
        $version = (string)$this->db()->value('SELECT extversion FROM pg_extension WHERE extname = ?', [ParadeDb::EXTENSION]);
        $languages = (new \ReflectionClassConstant(ParadeDb::class, 'STEMMERS'))->getValue();
        self::assertEmpty(
            array_diff((new \ReflectionClassConstant(ParadeDb::class, 'STOP_WORDS'))->getValue(), $languages),
            'every language with empty words is in the list that is tried here'
        );
        $table = 'pgsearch_test_languages';
        $this->db()->run(sprintf('DROP TABLE IF EXISTS "%s"', $table));
        $this->db()->run(sprintf('CREATE TABLE "%s" (id bigint PRIMARY KEY, ta text, tb text, tc text, td text)', $table));
        $this->db()->run(sprintf('INSERT INTO "%s" (id, ta) VALUES (1, \'winter jackets\')', $table));
        try {
            foreach ([...$languages, 'simple'] as $language) {
                $this->db()->run($paradeDb->indexSql($table . '_i', $table, $language, $version));
                $found = $this->db()->value(
                    sprintf('SELECT id FROM "%s" WHERE %s', $table, $paradeDb->match(':w', [])),
                    [':w' => 'winter']
                );
                self::assertSame(1, (int)$found, $language);
                $this->db()->run(sprintf('DROP INDEX "%s_i"', $table));
            }
        } finally {
            $this->db()->run(sprintf('DROP TABLE IF EXISTS "%s"', $table));
        }
    }

    #[DataProvider('languages')]
    public function testStoreViewInAnotherLanguage(string $language, string $tokenizer): void
    {
        $this->client->createIndex(
            self::SECOND,
            ['settings' => ['analysis' => ['filter' => ['default_stemmer' => ['language' => $language]]]]]
        );
        $this->client->addFieldsMapping(self::MAPPING, self::SECOND, 'document');
        $this->index(self::SECOND, [
            6 => ['name' => 'Winterjacken', 'sku' => 'WJ-6', 'category_ids' => [5], 'visibility' => 4],
        ]);
        $this->client->updateAlias(self::ALIAS, self::SECOND, self::FIRST);

        $definition = (string)$this->db()->value(
            "SELECT indexdef FROM pg_indexes WHERE tablename LIKE ? AND indexdef LIKE '%pdb.simple%'",
            ['%' . self::SECOND . '%']
        );
        self::assertMatchesRegularExpression($tokenizer, $definition);
        self::assertSame(ParadeDb::NAME, $this->meta(self::SECOND)['ranking']);
        self::assertSame([6], $this->ids(self::words('winterjacken')));
        // The ending is cut before the letters are compared, so the example has one wrong letter
        self::assertSame([6], $this->ids(self::words('winterjaken')), 'a letter is missing');
        self::assertSame([], $this->ids(self::words('jacket')), 'the English index answers no more');
    }

    public static function languages(): array
    {
        return [
            'endings and empty words of German' => ['german', "/stemmer=german.*stopwords_language=german/"],
            'endings and empty words of French' => ['french', "/stemmer=french.*stopwords_language=french/"],
            'Turkish has endings only' => ['turkish', "/pdb\\.simple\\('stemmer=turkish'\\)/"],
            // Postgres knows the language, and ParadeDB does not: words are compared as they are written
            'Lithuanian' => ['lithuanian', '/ta\\)?::pdb\\.simple\\)/'],
            'no language' => ['', '/ta\\)?::pdb\\.simple\\)/'],
        ];
    }

    public function testProductSavedAfterTheSettingChangedGoesIntoTheIndexAsItWasBuilt(): void
    {
        // The index of setUp() is ranked by ParadeDB
        $this->fresh(['postgres_ranking' => Ranking::BUILT_IN]);
        $this->index(self::FIRST, [
            5 => ['name' => 'Rain poncho', 'sku' => 'PN-5', 'category_ids' => [5], 'visibility' => 4],
        ]);
        self::assertSame([5], $this->ids(self::words('poncho')));
        self::assertSame([5], $this->ids(self::words('ponco')), 'the new product has its texts for ParadeDB');
    }

    public function testProductSavedAfterParadeDbAppearedGoesIntoTheIndexAsItWasBuilt(): void
    {
        // A shop that was indexed before ParadeDB was there, or with the built-in ranking
        $this->dropAll();
        $this->fresh(['postgres_ranking' => Ranking::BUILT_IN]);
        $this->index(self::FIRST, self::DOCUMENTS);
        $this->client->updateAlias(self::ALIAS, self::FIRST);

        $this->fresh(['postgres_ranking' => Ranking::AUTO]);
        $this->index(self::FIRST, [
            5 => ['name' => 'Rain poncho', 'sku' => 'PN-5', 'category_ids' => [5], 'visibility' => 4],
        ]);
        self::assertSame([5], $this->ids(self::words('poncho')));
        self::assertSame([], $this->ids(self::words('ponco')));
        self::assertSame('', $this->meta(self::FIRST)['ranking']);
        self::assertNull(
            (new \ReflectionProperty(Ranking::class, 'engine'))->getValue(Bootstrap::getObjectManager()->get(Ranking::class)),
            'Saving a product does not ask the database what is installed'
        );
    }

    public function testFullReindexMovesTheShopFromOneRankingToAnother(): void
    {
        // From ParadeDB to the built-in ranking: the old index answers until the new one is ready
        $this->fresh(['postgres_ranking' => Ranking::BUILT_IN]);
        $this->index(self::SECOND, self::DOCUMENTS);
        self::assertSame([1, 2], $this->ids(self::words('jaket')));
        $this->client->updateAlias(self::ALIAS, self::SECOND, self::FIRST);
        $this->client->deleteIndex(self::FIRST);
        self::assertSame([1, 2], $this->ids(self::words('jacket')));
        self::assertSame([], $this->ids(self::words('jaket')));

        // And back
        $this->fresh(['postgres_ranking' => Ranking::AUTO]);
        $this->index(self::FIRST, self::DOCUMENTS);
        self::assertSame([], $this->ids(self::words('jaket')));
        $this->client->updateAlias(self::ALIAS, self::FIRST, self::SECOND);
        $this->client->deleteIndex(self::SECOND);
        self::assertSame(ParadeDb::NAME, $this->meta(self::FIRST)['ranking']);
        self::assertSame([1, 2], $this->ids(self::words('jaket')));
    }

    public function testRankingNamedByHand(): void
    {
        $this->fresh(['postgres_ranking' => ParadeDb::NAME]);
        $this->index(self::SECOND, self::DOCUMENTS);
        self::assertSame(ParadeDb::NAME, $this->meta(self::SECOND)['ranking']);
        $this->client->deleteIndex(self::SECOND);

        if ($this->db()->value("SELECT 1 FROM pg_extension WHERE extname = 'pg_textsearch'")) {
            return;
        }
        $this->fresh(['postgres_ranking' => Ranking::TEXTSEARCH]);
        try {
            $this->index(self::SECOND, self::DOCUMENTS);
            self::fail('A ranking that the search database is not ready for is refused');
        } catch (LocalizedException $e) {
            self::assertStringContainsString('CREATE EXTENSION pg_textsearch', $e->getMessage());
        }
        self::assertFalse($this->client->indexExists(self::SECOND), 'nothing of the new index is left');
        self::assertSame(
            [],
            $this->db()->rows('SELECT relname FROM pg_class WHERE relname LIKE ?', ['pgsearch_' . self::SECOND . '%'])
        );
        self::assertSame([1, 2], $this->ids(self::words('jacket')), 'the shop goes on with the index it has');
    }

    public function testWithReplicasParadeDbIsUsedOnlyWhenItIsNamed(): void
    {
        $this->dropAll();
        $this->addSearchReplica();
        $this->fresh();
        $this->index(self::FIRST, self::DOCUMENTS);
        $this->client->updateAlias(self::ALIAS, self::FIRST);
        self::assertNotSame(ParadeDb::NAME, $this->meta(self::FIRST)['ranking']);
        self::assertSame([1, 2], $this->ids(self::words('jacket')));
        self::assertSame([], $this->ids(self::words('jaket')));

        // Who names ParadeDB has replicas that carry its index
        $this->dropAll();
        $this->fresh(['postgres_ranking' => ParadeDb::NAME]);
        $this->index(self::FIRST, self::DOCUMENTS);
        $this->client->updateAlias(self::ALIAS, self::FIRST);
        self::assertSame(ParadeDb::NAME, $this->meta(self::FIRST)['ranking']);
        self::assertSame(
            ['search_read', 'search'],
            Bootstrap::getObjectManager()->get('Genaker\PgSearch\Model\ReadDb')->connectionNames(),
            'searches are read from the replica'
        );
        self::assertSame([1, 2], $this->ids(self::words('jaket')));
    }

    public function testTypoPageHasCountsPricesAndPages(): void
    {
        $body = ['size' => 1, 'aggregations' => [
            'categories' => ['terms' => ['field' => 'category_ids', 'size' => 500]],
            'prices' => ['extended_stats' => ['field' => 'price_0_1']],
            'steps' => ['histogram' => ['field' => 'price_0_1', 'interval' => 10]],
        ]];
        foreach ([0 => ['1'], 1 => ['2']] as $from => $expected) {
            $answer = $this->search(self::words('jaket'), ['from' => $from] + $body);
            self::assertSame($expected, array_column($answer['hits']['hits'], '_id'));
            self::assertSame(2, $answer['hits']['total']['value']);
            $counts = array_column($answer['aggregations']['categories']['buckets'], 'doc_count', 'key');
            ksort($counts);
            self::assertSame([3 => 1, 4 => 1, 5 => 1], $counts);
            $prices = $answer['aggregations']['prices'];
            self::assertSame([2, 7.0, 50.5], [$prices['count'], $prices['min'], $prices['max']]);
            self::assertSame(
                [[0.0, 1], [50.0, 1]],
                array_map(static fn (array $b) => [$b['key'], $b['doc_count']], $answer['aggregations']['steps']['buckets'])
            );
        }
    }

    public function testWordsAndTyposCanBeSortedByPrice(): void
    {
        $cheapFirst = ['sort' => [['price_0_1' => ['order' => 'asc']]]];
        $dearFirst = ['sort' => [['price_0_1' => ['order' => 'desc']]]];
        foreach (['jacket', 'jaket'] as $text) {
            self::assertSame([2, 1], $this->ids(self::words($text), $cheapFirst), $text);
            self::assertSame([1, 2], $this->ids(self::words($text), $dearFirst), $text);
        }
    }

    public function testBestSellersAreHigherAlsoWithATypo(): void
    {
        $poncho = ['name' => 'Rain poncho', 'category_ids' => [5], 'visibility' => 4];
        $this->index(self::FIRST, [5 => $poncho + ['sku' => 'PN-5'], 6 => $poncho + ['sku' => 'PN-6']]);
        self::assertSame([5, 6], $this->ids(self::words('poncho')));

        $sales = $this->db()->tableName('pgsearch_sales');
        $this->db()->run(sprintf('DROP TABLE IF EXISTS "%s"', $sales));
        $this->db()->run(sprintf('CREATE TABLE "%s" (id bigint PRIMARY KEY, boost real NOT NULL)', $sales));
        $this->db()->run(sprintf('INSERT INTO "%s" VALUES (6, 1.5)', $sales));
        try {
            $this->fresh(['postgres_best_sellers' => '1']);
            self::assertSame([6, 5], $this->ids(self::words('poncho')));
            self::assertSame([6, 5], $this->ids(self::words('ponco')));
            $byPrice = ['sort' => [['_id' => ['order' => 'asc']]]];
            self::assertSame([5, 6], $this->ids(self::words('poncho'), $byPrice), 'another order is left alone');
        } finally {
            $this->db()->run(sprintf('DROP TABLE IF EXISTS "%s"', $sales));
        }
    }

    public function testSearchByMeaningAddsItsProductsAndThenTyposAreNotLookedFor(): void
    {
        $nearest = $this->createStub(Nearest::class);
        $nearest->method('find')->willReturn([3]);
        $nearest->method('isCode')->willReturn(false);
        $this->forgetObjects();
        Bootstrap::getObjectManager()->addSharedInstance($nearest, Nearest::class);
        $this->client = Bootstrap::getObjectManager()->create(Client::class);

        $answer = $this->search(self::words('jacket'));
        self::assertSame(3, $answer['hits']['total']['value']);
        self::assertSame(['1', '3', '2'], array_column($answer['hits']['hits'], '_id'), 'places by words and by meaning are added up');
        // The cap is found by its meaning, so the search is not empty and nothing is guessed
        self::assertSame([3], $this->ids(self::words('jaket')));
    }

    public function testEmptyWordsOfTheLanguageAreNotGuessed(): void
    {
        $this->index(self::FIRST, [
            5 => ['name' => 'Wish list', 'sku' => 'WL-5', 'category_ids' => [3], 'visibility' => 4],
        ]);
        // "with" is one letter from "wish"
        self::assertSame([1, 2], $this->ids(self::words('jaket with')));
        self::assertSame([1, 2], $this->ids(self::words('jacket with')));
        $all = self::words('jaket with');
        $all['bool']['should'][0]['match']['_search']['minimum_should_match'] = '100%';
        self::assertSame([1, 2], $this->ids($all), 'an empty word does not empty a search for all the words');
        $answer = $this->search(self::words('with from'));
        self::assertSame([], $answer['hits']['hits']);
        self::assertSame(0, $answer['hits']['total']['value']);
    }

    public function testOnlyTheBestThousandAreRankedAndTheRestAreFoundAfterThem(): void
    {
        $umbrellas = [];
        foreach (range(101, 1101) as $id) {
            $umbrellas[$id] = ['name' => 'Umbrella', 'sku' => 'U' . $id, 'visibility' => 4];
        }
        $umbrellas[2000] = ['name' => 'Umbrella', 'description' => 'An umbrella', 'sku' => 'UMBRELLA', 'visibility' => 4];
        $this->index(self::FIRST, $umbrellas);

        $answer = $this->search(self::words('umbrella'), ['size' => 5]);
        self::assertSame(1002, $answer['hits']['total']['value']);
        self::assertSame('2000', $answer['hits']['hits'][0]['_id'], 'the word is in two of its fields');
        self::assertGreaterThan(0, $answer['hits']['hits'][4]['_score']);
        $last = $this->search(self::words('umbrella'), ['size' => 10, 'from' => 1000])['hits']['hits'];
        self::assertCount(2, $last);
        self::assertLessThan($answer['hits']['hits'][4]['_score'], $last[0]['_score']);
    }

    public function testTypoPageShowsTheBestHundred(): void
    {
        $jackets = [];
        foreach (range(101, 201) as $id) {
            $jackets[$id] = ['name' => 'Jacket', 'sku' => 'J' . $id, 'visibility' => 4];
        }
        $this->index(self::FIRST, $jackets);
        self::assertSame(103, $this->search(self::words('jacket'))['hits']['total']['value']);
        $answer = $this->search(self::words('jaket'), ['size' => 10, 'from' => 95]);
        self::assertSame(100, $answer['hits']['total']['value']);
        self::assertCount(5, $answer['hits']['hits']);
    }
}
