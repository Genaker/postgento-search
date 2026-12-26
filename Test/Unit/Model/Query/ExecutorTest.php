<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Query;

use Genaker\PgSearch\Model\Db;
use Genaker\PgSearch\Model\Index\ParadeDb;
use Genaker\PgSearch\Model\Index\Store;
use Genaker\PgSearch\Model\Query\Compiler;
use Genaker\PgSearch\Model\Query\Executor;
use Genaker\PgSearch\Model\Query\Typos;
use Genaker\PgSearch\Model\Sales\BestSellers;
use Genaker\PgSearch\Model\Text\Token;
use Genaker\PgSearch\Model\Text\Words;
use Genaker\PgSearch\Model\Vector\Nearest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ExecutorTest extends TestCase
{
    private function error(string $state): \PDOException
    {
        $error = new \PDOException('failed');
        (new \ReflectionProperty(\Exception::class, 'code'))->setValue($error, $state);
        return $error;
    }

    private function store(string ...$tables): Store
    {
        $store = $this->createStub(Store::class);
        $store->method('resolve')->willReturnOnConsecutiveCalls(...array_map(
            static fn (string $table) => ['table' => $table, 'text' => $table . '_x', 'mapping' => [], 'meta' => []],
            $tables
        ));
        return $store;
    }

    public function testSearchThatMeetsAReindexIsRepeatedOnTheNewTables(): void
    {
        $asked = [];
        $db = $this->createStub(Db::class);
        $db->method('rows')->willReturnCallback(function (string $sql) use (&$asked) {
            $asked[] = str_contains($sql, '"old"') ? 'old' : 'new';
            return end($asked) === 'old' ? throw $this->error('42P01') : [[1, 7, null, null, null]];
        });
        $executor = new Executor($db, $this->store('old', 'new'), new Compiler($db, new Token(), new Words(), new ParadeDb()), $this->createStub(Nearest::class), $this->createStub(BestSellers::class), $this->createStub(Typos::class));
        $answer = $executor->search(['index' => 'a', 'body' => ['size' => 0]]);
        self::assertSame(['old', 'new'], $asked);
        self::assertSame(7, $answer['hits']['total']['value']);
    }

    #[DataProvider('requests')]
    public function testSalesCountOnlyInRelevance(array $query, array $sort, bool $expected): void
    {
        $asked = '';
        $db = $this->createStub(Db::class);
        $db->method('rows')->willReturnCallback(static function (string $sql) use (&$asked) {
            $asked = $sql;
            return [[1, 0, null, null, null]];
        });
        $sales = $this->createStub(BestSellers::class);
        $sales->method('table')->willReturn('sales');
        $executor = new Executor(
            $db,
            $this->store('t'),
            new Compiler($db, new Token(), new Words(), new ParadeDb()),
            $this->createStub(Nearest::class),
            $sales,
            $this->createStub(Typos::class)
        );
        $executor->search(['index' => 'a', 'body' => ['query' => $query, 'sort' => $sort, 'size' => 5]]);
        self::assertSame($expected, str_contains($asked, 'LEFT JOIN "sales"'));
    }

    public static function requests(): array
    {
        $words = ['match' => ['_search' => ['query' => 'jacket']]];
        return [
            'words by relevance' => [$words, [['_score' => ['order' => 'desc']]], true],
            'words by price' => [$words, [['price_0_1' => ['order' => 'asc']]], false],
            'category' => [['term' => ['category_ids' => 3]], [['position_category_3' => ['order' => 'asc']]], false],
            'category by relevance' => [['term' => ['category_ids' => 3]], [['_score' => ['order' => 'desc']]], false],
        ];
    }

    public function testOtherErrorsAreNotHidden(): void
    {
        $db = $this->createStub(Db::class);
        $db->method('rows')->willThrowException($this->error('42601'));
        $executor = new Executor($db, $this->store('old'), new Compiler($db, new Token(), new Words(), new ParadeDb()), $this->createStub(Nearest::class), $this->createStub(BestSellers::class), $this->createStub(Typos::class));
        $this->expectException(\PDOException::class);
        $executor->search(['index' => 'a', 'body' => ['size' => 0]]);
    }

    private const TYPED = ['bool' => ['should' => [['match' => ['_search' => ['query' => 'swetter']]]], 'minimum_should_match' => 1]];

    public function testProductsWithATypoTakeThePlaceOfAnEmptyAnswer(): void
    {
        $asked = [];
        $db = $this->createStub(Db::class);
        $db->method('arrayLiteral')->willReturnCallback(static fn (array $values) => '{' . implode(',', $values) . '}');
        $db->method('rows')->willReturnCallback(static function (string $sql, array $params) use (&$asked) {
            $asked[] = $params;
            return isset($params[':places'])
                ? [[0, 7, 0.09, 1, null], [1, 1, null, null, null]]
                : [[1, 0, null, null, null]];
        });
        $typos = $this->createMock(Typos::class);
        $typos->expects(self::once())->method('find')->with(self::anything(), 'swetter', false)->willReturn([7, 9]);
        $store = $this->createStub(Store::class);
        $store->method('resolve')->willReturn(['table' => 't', 'text' => 't_x', 'mapping' => [], 'meta' => []]);
        $executor = new Executor(
            $db,
            $store,
            new Compiler($db, new Token(), new Words(), new ParadeDb()),
            $this->createStub(Nearest::class),
            $this->createStub(BestSellers::class),
            $typos
        );
        $answer = $executor->search(['index' => 'a', 'body' => ['query' => self::TYPED, 'size' => 5]]);
        self::assertSame(1, $answer['hits']['total']['value']);
        self::assertSame('7', $answer['hits']['hits'][0]['_id']);
        self::assertCount(2, $asked);
        self::assertSame('{7,9}', $asked[1][':places']);
        // The second page of the same search is answered by the same products, without another look for typos
        $executor->search(['index' => 'a', 'body' => ['query' => self::TYPED, 'size' => 5, 'from' => 5]]);
        self::assertSame('{7,9}', $asked[2][':places']);
    }

    public function testTyposKeepTheSearchForAllTheWords(): void
    {
        $db = $this->createStub(Db::class);
        $db->method('rows')->willReturn([[1, 0, null, null, null]]);
        $typos = $this->createMock(Typos::class);
        $typos->expects(self::once())->method('find')->with(self::anything(), 'red swetter', true)->willReturn([]);
        $executor = new Executor(
            $db,
            $this->store('t'),
            new Compiler($db, new Token(), new Words(), new ParadeDb()),
            $this->createStub(Nearest::class),
            $this->createStub(BestSellers::class),
            $typos
        );
        // As Magento sends it with Minimum Terms to Match of 100%
        $query = ['bool' => [
            'should' => [['match' => ['_search' => ['query' => 'red swetter', 'minimum_should_match' => '100%']]]],
            'minimum_should_match' => 1,
        ]];
        self::assertSame(0, $executor->search(['index' => 'a', 'body' => ['query' => $query, 'size' => 0]])['hits']['total']['value']);
    }

    public function testSearchThatFindsProductsDoesNotLookForTypos(): void
    {
        $db = $this->createStub(Db::class);
        $db->method('rows')->willReturn([[1, 3, null, null, null]]);
        $typos = $this->createMock(Typos::class);
        $typos->expects(self::never())->method('find');
        $executor = new Executor(
            $db,
            $this->store('t'),
            new Compiler($db, new Token(), new Words(), new ParadeDb()),
            $this->createStub(Nearest::class),
            $this->createStub(BestSellers::class),
            $typos
        );
        self::assertSame(3, $executor->search(['index' => 'a', 'body' => ['query' => self::TYPED, 'size' => 0]])['hits']['total']['value']);
    }
}
