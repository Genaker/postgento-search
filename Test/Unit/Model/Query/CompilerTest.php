<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Query;

use Genaker\PgSearch\Model\Db;
use Genaker\PgSearch\Model\Index\ParadeDb;
use Genaker\PgSearch\Model\Query\Columns;
use Genaker\PgSearch\Model\Query\Compiler;
use Genaker\PgSearch\Model\Text\Token;
use Genaker\PgSearch\Model\Text\Words;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CompilerTest extends TestCase
{
    private const DICTIONARY = ['category_ids' => ['12' => 7], 'visibility' => ['2' => 1, '4' => 2]];

    private function db(): Db
    {
        return new Db(
            $this->createStub(ResourceConnection::class),
            $this->createStub(DeploymentConfig::class),
            $this->createStub(LoggerInterface::class)
        );
    }

    private function compile(array $query, array $meta = []): array
    {
        $compiler = new Compiler($this->db(), new Token(), new Words(), new ParadeDb());
        $meta += [
            'cfg' => 'english',
            'classes' => ['name' => 'B', 'sku' => 'A'],
            'facets' => ['category_ids', 'visibility'],
        ];
        $columns = new Columns(['price_0_1' => 3], ['price_0_1' => ['type' => 'double']]);
        return $compiler->compile($query, $meta, self::DICTIONARY, $columns);
    }

    public function testCategoryPageReadsOnlyTheNarrowTable(): void
    {
        $sql = $this->compile(['bool' => ['must' => [
            ['term' => ['category_ids' => '12']],
            ['terms' => ['visibility' => ['2', '4']]],
        ]]]);
        self::assertSame("(h.facets && '{7}'::int[] AND h.facets && '{1,2}'::int[])", $sql['where']);
        self::assertSame('0', $sql['score']);
        self::assertSame('', $sql['rank']);
    }

    public function testFilterValueThatNoDocumentHasFindsNothing(): void
    {
        self::assertSame('FALSE', $this->compile(['term' => ['category_ids' => '999']])['where']);
    }

    public function testPriceRangeIsBound(): void
    {
        $sql = $this->compile(['range' => ['price_0_1' => ['gte' => '50', 'lte' => '99.999']]]);
        self::assertSame('h.n3 >= :w1::float8 AND h.n3 <= :w2::float8', $sql['where']);
        self::assertSame([':w1' => '50', ':w2' => '99.999'], $sql['whereParams']);
    }

    public function testCustomerTextNeverGetsIntoTheStatement(): void
    {
        $sql = $this->compile(['match' => ['name' => ['query' => "bag' | !(x) & :* -- \\", 'boost' => 6]]]);
        self::assertStringNotContainsString('bag', $sql['where'] . $sql['score']);
        self::assertSame(['bag:B | x:B'], array_values($sql['whereParams']));
    }

    public function testAPhraseThatMagentoRepeatsForManyFieldsIsLookedForOnce(): void
    {
        $match = static fn (string $field) => ['match' => [$field => ['query' => '50']]];
        $sql = $this->compile([
            'bool' => [
                'must' => [['range' => ['price_0_1' => ['gte' => '50']]]],
                'should' => [$match('_search'), $match('name'), $match('_search'), $match('name')],
                'minimum_should_match' => 1,
            ],
        ]);
        self::assertSame(2, substr_count($sql['where'], 'to_tsquery'));
        self::assertCount(3, $sql['whereParams'], 'A price and a word have different types, so they never share one');
    }

    public function testPhrasePrefix(): void
    {
        $sql = $this->compile(['match_phrase_prefix' => ['name' => ['query' => 'yoga str']]]);
        self::assertSame(['yoga:B <-> str:*B'], array_values($sql['whereParams']));
    }

    public function testBm25RanksWordsOnceAndPhrasesStayBuiltIn(): void
    {
        $sql = $this->compile(
            ['bool' => ['should' => [
                ['match' => ['_search' => ['query' => 'yoga strap', 'boost' => 2]]],
                ['match' => ['name' => ['query' => 'yoga strap', 'boost' => 6]]],
                ['match_phrase_prefix' => ['name' => ['query' => 'yoga strap', 'boost' => 6]]],
            ], 'minimum_should_match' => 1]],
            ['bm25' => 'idx']
        );
        self::assertSame('yoga strap', $sql['scoreParams'][':rank']);
        self::assertStringContainsString("to_bm25query(:rank::text, 'idx')", $sql['rank']);
        self::assertStringStartsWith('COALESCE(-b.distance, 0) + ', $sql['score']);
        self::assertSame(1, substr_count($sql['score'], 'ts_rank_cd'));
    }

    public function testParadeDbRanksEveryWeightClassOnItsOwn(): void
    {
        $sql = $this->compile(
            ['bool' => ['should' => [
                ['match' => ['_search' => ['query' => 'yoga strap', 'boost' => 2]]],
                ['match' => ['name' => ['query' => 'yoga strap', 'boost' => 6]]],
            ], 'minimum_should_match' => 1]],
            ['bm25' => 'idx', 'ranking' => 'paradedb', 'weights' => ['A' => 1.0, 'B' => 0.5]]
        );
        self::assertSame('yoga strap', $sql['scoreParams'][':rank']);
        self::assertSame(
            'SELECT id, -pdb.score(id) AS distance FROM "%s" WHERE (ta ||| :rank::text::pdb.boost(1.000000)'
            . ' OR tb ||| :rank::text::pdb.boost(0.500000) OR tc ||| :rank::text::pdb.boost(0.200000)'
            . ' OR td ||| :rank::text::pdb.boost(0.100000)) ORDER BY pdb.score(id) DESC LIMIT 1000',
            $sql['rank']
        );
        self::assertSame('COALESCE(-b.distance, 0)', $sql['score']);
        self::assertStringNotContainsString('to_bm25query', $sql['rank']);
    }

    public function testRankingLeavesOutProductsThatCustomersDoNotSee(): void
    {
        $query = ['match' => ['_search' => ['query' => 'yoga', 'boost' => 2]]];
        $sql = $this->compile($query, ['bm25' => 'idx', 'hidden' => true]);
        self::assertStringContainsString('FROM "%s" WHERE NOT hidden ORDER BY', $sql['rank']);
        $sql = $this->compile($query, ['bm25' => 'idx', 'hidden' => true, 'ranking' => 'paradedb']);
        self::assertStringContainsString(') AND NOT hidden ORDER BY', $sql['rank']);
    }

    public function testProductsWithACloseMeaningAreFoundToo(): void
    {
        $compiler = new Compiler($this->db(), new Token(), new Words(), new ParadeDb());
        $query = ['bool' => [
            'must' => [['term' => ['visibility' => '4']]],
            'should' => [['match' => ['_search' => ['query' => 'Warm clothes']]]],
            'minimum_should_match' => 1,
        ]];
        self::assertSame('Warm clothes', $compiler->searchText($query));
        $meta = ['cfg' => 'english', 'classes' => [], 'facets' => ['visibility']];
        $sql = $compiler->compile($query, $meta, self::DICTIONARY, new Columns([], []), [5, 3]);
        self::assertStringContainsString("h.facets && '{2}'::int[] AND (x.fts @@", $sql['where']);
        self::assertStringContainsString(' OR x.id = ANY(', $sql['where']);
    }

    #[DataProvider('wordModes')]
    public function testSearchForAllTheWordsIsRecognised(array $spec, bool $all): void
    {
        $compiler = new Compiler($this->db(), new Token(), new Words(), new ParadeDb());
        $query = ['bool' => [
            'must' => [['term' => ['visibility' => '4']]],
            'should' => [['match' => ['_search' => ['query' => 'Warm clothes'] + $spec]]],
            'minimum_should_match' => 1,
        ]];
        self::assertSame($all, $compiler->searchesAllWords($query));
        self::assertSame('Warm clothes', $compiler->searchText($query));
        $meta = ['cfg' => 'english', 'classes' => [], 'facets' => ['visibility']];
        $sql = $compiler->compile($query, $meta, self::DICTIONARY, new Columns([], []));
        self::assertContains($all ? 'warm & clothes' : 'warm | clothes', $sql['whereParams']);
    }

    public static function wordModes(): array
    {
        return [
            'any word, as Magento asks by default' => [[], false],
            'the setting Minimum Terms to Match of 100%' => [['minimum_should_match' => '100%'], true],
            'the operator of OpenSearch' => [['operator' => 'AND'], true],
            'a part of the words is any word' => [['minimum_should_match' => '75%'], false],
        ];
    }

    public function testRequestWithoutWordsSearchesNoWords(): void
    {
        $compiler = new Compiler($this->db(), new Token(), new Words(), new ParadeDb());
        $query = ['bool' => ['must' => [['term' => ['visibility' => '4']]]]];
        self::assertSame('', $compiler->searchText($query));
        self::assertFalse($compiler->searchesAllWords($query));
    }

    /**
     * Not one of these may become a query without a condition, because it would find the whole catalog
     */
    public function testNothingToLookForFindsNothing(): void
    {
        self::assertSame('FALSE', $this->compile(['match' => ['_search' => ['query' => '" -- %']]])['where']);
        self::assertSame('FALSE', $this->compile(['terms' => ['visibility' => []]])['where']);
        self::assertSame('FALSE', $this->compile(['term' => ['brand' => '']])['where']);
    }

    public function testShouldIsRequiredOnlyWhenItStandsAloneOrMagentoAsksForIt(): void
    {
        $visible = ['term' => ['visibility' => '4']];
        $category = ['term' => ['category_ids' => '12']];
        self::assertSame("((h.facets && '{7}'::int[]))", $this->compile(['bool' => ['should' => [$category]]])['where']);
        self::assertSame("(h.facets && '{2}'::int[])", $this->compile(['bool' => ['must' => [$visible], 'should' => [$category]]])['where']);
        self::assertSame(
            "(h.facets && '{2}'::int[] AND (h.facets && '{7}'::int[]))",
            $this->compile(['bool' => ['must' => [$visible], 'should' => [$category], 'minimum_should_match' => 1]])['where']
        );
    }

    public function testUnknownClauseIsReported(): void
    {
        $this->expectException(LocalizedException::class);
        $this->compile(['geo_shape' => []]);
    }
}
