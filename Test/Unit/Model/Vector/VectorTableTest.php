<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Vector;

use Genaker\PgSearch\Model\Db;
use Genaker\PgSearch\Model\Vector\Settings;
use Genaker\PgSearch\Model\Vector\VectorTable;
use PHPUnit\Framework\TestCase;

class VectorTableTest extends TestCase
{
    /** @var string[] */
    private array $sql = [];

    /**
     * @param string[] $existing Names of tables and indexes that are already there
     */
    private function table(bool $compact, array $existing = []): VectorTable
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('isCompact')->willReturn($compact);
        $settings->method('dimensions')->willReturn(768);
        $db = $this->createStub(Db::class);
        $db->method('tableName')->willReturnArgument(0);
        $db->method('value')->willReturnCallback(
            static fn (string $sql, array $params = []) => !$params || in_array(trim($params[0], '"'), $existing, true)
                ? '1' : null
        );
        $db->method('run')->willReturnCallback(function (string $sql, array $params = []): \PDOStatement {
            $this->sql[] = $sql . ($params ? ' <- ' . implode(',', $params) : '');
            return $this->createStub(\PDOStatement::class);
        });
        return new VectorTable($db, $settings);
    }

    public function testAnotherKindOfIndexKeepsTheVectors(): void
    {
        $this->table(true, ['pgsearch_vector_s', 'pgsearch_vector_s_ih'])->create('s');
        self::assertSame(
            [
                'CREATE INDEX "pgsearch_vector_s_ib" ON "pgsearch_vector_s" USING hnsw'
                . ' ((binary_quantize(embedding)::bit(768)) bit_hamming_ops)',
                'DROP INDEX IF EXISTS "pgsearch_vector_s_ih"',
            ],
            $this->sql
        );
    }

    public function testCompactIndexFindsMoreAndSortsThemByTheFullVectors(): void
    {
        $table = $this->table(true);
        self::assertSame(
            'SELECT v.hash, v.embedding <=> q AS distance FROM (SELECT c.hash, c.embedding FROM "pgsearch_vector_s" AS c'
            . ' ORDER BY binary_quantize(c.embedding)::bit(768) <~> binary_quantize(q)::bit(768) LIMIT 400) AS v'
            . ' ORDER BY distance LIMIT 100',
            $table->neighbours('s', 'q', 100)
        );
        $table->prepareScan(100);
        $table->prepareScan(100);
        $table->prepareScan(500);
        self::assertSame(
            ["SELECT set_config('hnsw.ef_search', ?, false) <- 400", "SELECT set_config('hnsw.ef_search', ?, false) <- 1000"],
            $this->sql
        );
    }

    public function testPreciseIndexNeedsNoSecondLook(): void
    {
        self::assertSame(
            'SELECT v.hash, v.embedding <=> q AS distance FROM "pgsearch_vector_s" AS v ORDER BY v.embedding <=> q LIMIT 100',
            $this->table(false)->neighbours('s', 'q', 100)
        );
    }
}
