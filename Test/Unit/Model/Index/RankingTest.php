<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Index;

use Genaker\PgSearch\Model\Db;
use Genaker\PgSearch\Model\Index\ParadeDb;
use Genaker\PgSearch\Model\Index\Ranking;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RankingTest extends TestCase
{
    /**
     * @param array<string, string> $settings Path of a setting => its value
     */
    private function ranking(Db $db, array $settings = []): Ranking
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(static fn (string $path) => $settings[$path] ?? null);
        return new Ranking($db, $config, new ParadeDb());
    }

    private const PARADEDB = ['pg_search' => '0.28.4'];
    private const TEXTSEARCH = ['pg_textsearch' => '1.7.0'];

    /**
     * @param array<string, string> $installed Extension that the search database has => its version
     */
    private function db(array $installed = [], bool $separate = false, bool $replicas = false): Db
    {
        $db = $this->createStub(Db::class);
        $db->method('value')->willReturnCallback(
            static fn (string $sql, array $params = []) => $installed[$params[0] ?? ''] ?? false
        );
        $db->method('isSeparate')->willReturn($separate);
        $db->method('hasReplicas')->willReturn($replicas);
        return $db;
    }

    public function testImportantFieldsAreRepeated(): void
    {
        $row = ['a' => 'sku', 'b' => 'name', 'c' => 'text', 'd' => ''];
        self::assertSame(
            'sku sku sku name name text',
            $this->ranking($this->createStub(Db::class))->body($row, ['A' => 1.0, 'B' => 0.6, 'C' => 0.1])
        );
    }

    #[DataProvider('found')]
    public function testAutomaticRankingTakesTheBestThatIsThere(array $installed, bool $separate, string $expected): void
    {
        self::assertSame($expected, $this->ranking($this->db($installed, $separate))->engine());
        self::assertSame($expected, $this->ranking($this->db($installed, $separate), [Ranking::PATH => 'auto'])->engine());
    }

    public static function found(): array
    {
        return [
            'nothing installed' => [[], false, ''],
            'nothing installed, a search database' => [[], true, ''],
            'pg_textsearch' => [self::TEXTSEARCH, false, Ranking::TEXTSEARCH],
            'ParadeDB in a search database' => [self::PARADEDB, true, ParadeDb::NAME],
            'the oldest ParadeDB that has what the module asks for' => [['pg_search' => '0.25.0'], true, ParadeDb::NAME],
            'both in a search database' => [self::PARADEDB + self::TEXTSEARCH, true, ParadeDb::NAME],
            // The database of the shop is never ranked by ParadeDB, even when somebody has put the extension there
            'ParadeDB in the database of the shop' => [self::PARADEDB, false, ''],
            'both in the database of the shop' => [self::PARADEDB + self::TEXTSEARCH, false, Ranking::TEXTSEARCH],
            // It has no index of the type "paradedb": a reindex would fail
            'a ParadeDB that is too old' => [['pg_search' => '0.24.2'], true, ''],
            'a ParadeDB that is too old, and pg_textsearch' => [['pg_search' => '0.19.5'] + self::TEXTSEARCH, true, Ranking::TEXTSEARCH],
        ];
    }

    public function testAutomaticRankingLeavesParadeDbAloneWhenSearchesAreReadFromReplicas(): void
    {
        // ParadeDB Community does not copy its index to physical replicas
        self::assertSame('', $this->ranking($this->db(self::PARADEDB, true, true))->engine());
        self::assertSame(
            Ranking::TEXTSEARCH,
            $this->ranking($this->db(self::PARADEDB + self::TEXTSEARCH, true, true))->engine()
        );
        self::assertSame(
            ParadeDb::NAME,
            $this->ranking($this->db(self::PARADEDB, true, true), [Ranking::PATH => 'paradedb'])->engine(),
            'who names ParadeDB has replicas that carry its index'
        );
    }

    public function testBuiltInRankingDoesNotAskTheDatabase(): void
    {
        $db = $this->createMock(Db::class);
        $db->expects(self::never())->method('value');
        self::assertSame('', $this->ranking($db, [Ranking::PATH => 'builtin'])->engine());
    }

    public function testTheDatabaseIsAskedOnce(): void
    {
        $db = $this->createMock(Db::class);
        $db->method('isSeparate')->willReturn(true);
        $db->expects(self::once())->method('value')->with(self::anything(), ['pg_search'])->willReturn('0.28.4');
        $ranking = $this->ranking($db);
        self::assertSame(ParadeDb::NAME, $ranking->engine());
        self::assertSame(ParadeDb::NAME, $ranking->engine());
    }

    public function testChosenRankingIsUsed(): void
    {
        $both = self::PARADEDB + self::TEXTSEARCH;
        self::assertSame(Ranking::TEXTSEARCH, $this->ranking($this->db($both, true), [Ranking::PATH => 'textsearch'])->engine());
        self::assertSame(ParadeDb::NAME, $this->ranking($this->db($both, true), [Ranking::PATH => 'paradedb'])->engine());
    }

    #[DataProvider('notReady')]
    public function testChosenRankingSaysWhatTheSearchDatabaseLacks(string $chosen, array $installed, bool $separate, string $message): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        $this->ranking($this->db($installed, $separate), [Ranking::PATH => $chosen])->engine();
    }

    public static function notReady(): array
    {
        return [
            'ParadeDB, search in the database of the shop' => ['paradedb', self::PARADEDB, false, 'needs a search database of its own'],
            'ParadeDB, a search database without it' => ['paradedb', self::TEXTSEARCH, true, 'CREATE EXTENSION pg_search'],
            'ParadeDB that is too old' => ['paradedb', ['pg_search' => '0.24.2'], true, '0.24.2 in the search database is too old: version 0.25.0'],
            'pg_textsearch that is not there' => ['textsearch', self::PARADEDB, true, 'CREATE EXTENSION pg_textsearch'],
        ];
    }

    public function testIndexOfEachEngine(): void
    {
        $asked = [];
        $db = $this->createStub(Db::class);
        $db->method('value')->willReturn('0.25.3');
        $db->method('run')->willReturnCallback(function (string $sql) use (&$asked) {
            $asked[] = $sql;
            return $this->createStub(\PDOStatement::class);
        });
        $ranking = $this->ranking($db);
        $ranking->createIndex('i', 't', 'english');
        $ranking->createIndex('i', 't', 'english', ParadeDb::NAME);
        self::assertSame('CREATE INDEX IF NOT EXISTS "i" ON "t" USING bm25 (body) WITH (text_config = \'english\')', $asked[0]);
        self::assertStringStartsWith('CREATE INDEX IF NOT EXISTS "i" ON "t" USING paradedb (id, (ta::pdb.simple(', $asked[1]);
        self::assertStringEndsWith(" WITH (key_field = 'id')", $asked[1], 'the statement follows the installed version');
        $ranking->createIndex('i', 't', 'english', hasHidden: true);
        $ranking->createIndex('i', 't', 'english', ParadeDb::NAME, true);
        self::assertStringEndsWith(" WITH (text_config = 'english') WHERE NOT hidden", $asked[2]);
        self::assertStringEndsWith(" WITH (key_field = 'id') WHERE NOT hidden", $asked[3]);
    }

    public function testIndexOfANewerParadeDbDoesNotNameItsKey(): void
    {
        $asked = [];
        $db = $this->createStub(Db::class);
        $db->method('value')->willReturn('0.28.4');
        $db->method('run')->willReturnCallback(function (string $sql) use (&$asked) {
            $asked[] = $sql;
            return $this->createStub(\PDOStatement::class);
        });
        $this->ranking($db)->createIndex('i', 't', 'english', ParadeDb::NAME);
        self::assertStringEndsWith("'stopwords_language=english')))", $asked[0]);
    }
}
