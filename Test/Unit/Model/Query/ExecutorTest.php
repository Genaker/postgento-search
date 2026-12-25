<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Query;

use Genaker\PgSearch\Model\Db;
use Genaker\PgSearch\Model\Index\Store;
use Genaker\PgSearch\Model\Query\Compiler;
use Genaker\PgSearch\Model\Query\Executor;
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
        $executor = new Executor($db, $this->store('old', 'new'), new Compiler($db, new Token(), new Words()), $this->createStub(Nearest::class), $this->createStub(BestSellers::class));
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
            new Compiler($db, new Token(), new Words()),
            $this->createStub(Nearest::class),
            $sales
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
        $executor = new Executor($db, $this->store('old'), new Compiler($db, new Token(), new Words()), $this->createStub(Nearest::class), $this->createStub(BestSellers::class));
        $this->expectException(\PDOException::class);
        $executor->search(['index' => 'a', 'body' => ['size' => 0]]);
    }
}
