<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model;

use Genaker\PgSearch\Model\Db;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class DbTest extends TestCase
{
    #[DataProvider('connections')]
    public function testConnections(array $configured, bool $reading, array $expected): void
    {
        $config = $this->createStub(DeploymentConfig::class);
        $config->method('get')->willReturn(array_fill_keys($configured, []));
        $db = new Db(
            $this->createStub(ResourceConnection::class),
            $config,
            $this->createStub(LoggerInterface::class),
            $reading
        );
        $names = $db->connectionNames();
        $last = array_pop($names);
        sort($names);
        self::assertSame($expected, [...$names, $last]);
    }

    private function db(array $connections, bool $reading, LoggerInterface $log): Db
    {
        $config = $this->createStub(DeploymentConfig::class);
        $config->method('get')->willReturn(array_fill_keys(array_keys($connections), []));
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnectionByName')->willReturnCallback(function (string $name) use ($connections) {
            $connections[$name] ?? throw new \RuntimeException($name . ' is down');
            $adapter = $this->createStub(Mysql::class);
            $adapter->method('getConnection')->willReturn($connections[$name]);
            return $adapter;
        });
        return new Db($resource, $config, $log, $reading);
    }

    private function pdo(string $driver = 'pgsql'): \PDO
    {
        $pdo = $this->createStub(\PDO::class);
        $pdo->method('getAttribute')->willReturn($driver);
        return $pdo;
    }

    public function testSearchGoesOnWithoutAReplicaThatIsDown(): void
    {
        $log = $this->createMock(LoggerInterface::class);
        $log->expects(self::once())->method('critical');
        $search = $this->pdo();
        self::assertSame($search, $this->db(['default' => $this->pdo(), 'search' => $search, 'search_read' => null], true, $log)->pdo());
    }

    public function testMainDatabaseIsNotAskedWhenTheSearchDatabaseIsDown(): void
    {
        $this->expectExceptionMessage('search is down');
        $this->db(['default' => $this->pdo(), 'search' => null], true, $this->createStub(LoggerInterface::class))->pdo();
    }

    public function testMysqlIsRefusedWithAnExplanation(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('needs a PostgreSQL database');
        $this->db(['default' => $this->pdo('mysql')], false, $this->createStub(LoggerInterface::class))->pdo();
    }

    #[DataProvider('searchDatabases')]
    public function testItKnowsWhetherSearchHasADatabaseOfItsOwnAndReplicas(array $configured, bool $separate, bool $replicas): void
    {
        $db = $this->db(array_fill_keys($configured, null), false, $this->createStub(LoggerInterface::class));
        self::assertSame($separate, $db->isSeparate());
        self::assertSame($replicas, $db->hasReplicas());
    }

    public static function searchDatabases(): array
    {
        return [
            'the database of the shop' => [['default', 'indexer'], false, false],
            'a search database' => [['default', 'search'], true, false],
            'a search database with a replica' => [['default', 'search', 'search_read'], true, true],
            'several replicas' => [['default', 'search', 'search_read_1', 'search_read_2'], true, true],
            // Without "search" they are not used, and ParadeDB is not either
            'replicas without the search database' => [['default', 'search_read'], false, true],
            'a name that only looks alike' => [['default', 'searching', 'research_read'], false, false],
        ];
    }

    public function testListIsOneParameter(): void
    {
        self::assertSame(
            '{"1","a \\"quote\\"","back\\\\slash","{x,y}",""}',
            $this->db(['default' => null], false, $this->createStub(LoggerInterface::class))
                ->arrayLiteral([1, 'a "quote"', 'back\\slash', '{x,y}', ''])
        );
    }

    public static function connections(): array
    {
        return [
            'one database for everything' => [['default'], true, ['default']],
            'indexing goes to the search database' => [['default', 'search', 'search_read'], false, ['search']],
            'searches without replicas' => [['default', 'search'], true, ['search']],
            'searches with replicas, never the main database' => [
                ['default', 'search', 'search_read', 'search_read_2'],
                true,
                ['search_read', 'search_read_2', 'search'],
            ],
            'replica of the main database' => [['default', 'search_read'], true, ['search_read', 'default']],
        ];
    }
}
