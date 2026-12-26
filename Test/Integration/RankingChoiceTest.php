<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Integration;

use Genaker\PgSearch\Model\Client;
use Genaker\PgSearch\Model\Db;
use Genaker\PgSearch\Model\Index\ParadeDb;
use Genaker\PgSearch\Model\Index\Ranking;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ObjectManager;
use Magento\TestFramework\Helper\Bootstrap;

/**
 * The ranking in a shop whose search tables are in the shop's own database, as most shops have them: what the
 * automatic choice takes, what can be named, and that an index made by an earlier version of the module goes on
 *
 * @magentoDbIsolation disabled
 */
class RankingChoiceTest extends SearchEngineTest
{
    protected function setUp(): void
    {
        $this->fresh();
        if ($this->db()->isSeparate()) {
            self::markTestSkipped('Search has a database of its own here: see ParadeDbTest');
        }
        parent::setUp();
    }

    protected function tearDown(): void
    {
        // A ranking that a test chose must not reach the next one
        Bootstrap::getObjectManager()->get(MutableScopeConfigInterface::class)->clean();
        $this->fresh();
        parent::tearDown();
        Bootstrap::getObjectManager()->get(MutableScopeConfigInterface::class)->clean();
    }

    /**
     * As in a new request: nothing of this module is in memory
     *
     * @param array<string, string> $settings Name of a setting under catalog/search => its value
     */
    private function fresh(array $settings = []): void
    {
        $objects = Bootstrap::getObjectManager();
        $made = (new \ReflectionProperty(ObjectManager::class, '_sharedInstances'))->getValue($objects);
        foreach (array_keys($made) as $name) {
            if (str_starts_with(ltrim($name, '\\'), 'Genaker\PgSearch\\')) {
                $objects->removeSharedInstance($name);
            }
        }
        foreach (['engine' => 'postgres'] + $settings as $name => $value) {
            $objects->get(MutableScopeConfigInterface::class)->setValue('catalog/search/' . $name, $value);
        }
        $this->client = $objects->create(Client::class);
    }

    private function db(): Db
    {
        return Bootstrap::getObjectManager()->get(Db::class);
    }

    private function registry(): string
    {
        return $this->db()->tableName('pgsearch_index');
    }

    private function meta(string $index): array
    {
        return (array)json_decode(
            (string)$this->db()->value(sprintf('SELECT meta FROM "%s" WHERE name = ?', $this->registry()), [$index]),
            true
        );
    }

    private function hasTextsearch(): bool
    {
        return (bool)$this->db()->value("SELECT 1 FROM pg_extension WHERE extname = 'pg_textsearch'");
    }

    public function testAutomaticChoiceNeverTakesParadeDbInTheShopDatabase(): void
    {
        $meta = $this->meta(self::FIRST);
        self::assertSame($this->hasTextsearch() ? Ranking::TEXTSEARCH : '', $meta['ranking']);
        self::assertSame($this->hasTextsearch(), (bool)($meta['body'] ?? false));
        self::assertSame($this->hasTextsearch(), isset($meta['bm25']));
        self::assertSame([1, 2], $this->ids(self::words('jacket')));
        $answer = $this->search(self::words('jaket'));
        self::assertSame([], $answer['hits']['hits'], 'typos are forgiven only with ParadeDB');
        self::assertSame(0, $answer['hits']['total']['value']);
    }

    public function testBuiltInRankingCanBeNamed(): void
    {
        $this->fresh(['postgres_ranking' => Ranking::BUILT_IN]);
        $this->index(self::SECOND, self::DOCUMENTS);
        $this->client->updateAlias(self::ALIAS, self::SECOND, self::FIRST);
        $meta = $this->meta(self::SECOND);
        self::assertSame('', $meta['ranking']);
        self::assertFalse((bool)($meta['body'] ?? false));
        self::assertArrayNotHasKey('bm25', $meta);
        self::assertSame([1, 2], $this->ids(self::words('jacket')));
    }

    public function testParadeDbCannotBeNamedWithoutASearchDatabase(): void
    {
        $this->fresh(['postgres_ranking' => ParadeDb::NAME]);
        try {
            $this->index(self::SECOND, self::DOCUMENTS);
            self::fail('ParadeDB is refused in the shop database');
        } catch (LocalizedException $e) {
            self::assertStringContainsString('search database of its own', $e->getMessage());
        }
        self::assertFalse($this->client->indexExists(self::SECOND), 'nothing of the new index is left');
        self::assertSame(
            [],
            $this->db()->rows('SELECT relname FROM pg_class WHERE relname LIKE ?', ['pgsearch_' . self::SECOND . '%'])
        );
        self::assertSame([1, 2], $this->ids(self::words('jacket')), 'the shop goes on with the index it has');
    }

    public function testIndexMadeBeforeRankingsHadNamesGoesOn(): void
    {
        // An earlier version of the module wrote no "ranking" into the index: only whether pg_textsearch ranks it
        $this->index(self::SECOND, []);
        $this->db()->run(
            sprintf('UPDATE "%s" SET meta = meta - \'ranking\' WHERE name IN (?, ?)', $this->registry()),
            [self::FIRST, self::SECOND]
        );
        $this->fresh();
        self::assertArrayNotHasKey('ranking', $this->meta(self::FIRST));

        self::assertSame([1, 2], $this->ids(self::words('jacket')), 'the index that is live answers');
        $this->index(self::FIRST, [
            5 => ['name' => 'Rain poncho', 'sku' => 'PN-5', 'category_ids' => [5], 'visibility' => 4],
        ]);
        self::assertSame([5], $this->ids(self::words('poncho')), 'a saved product goes into it');

        // A reindex that the earlier version began is finished by this one
        $this->index(self::SECOND, self::DOCUMENTS);
        $this->client->updateAlias(self::ALIAS, self::SECOND, self::FIRST);
        self::assertSame($this->hasTextsearch(), isset($this->meta(self::SECOND)['bm25']));
        self::assertSame([1, 2], $this->ids(self::words('jacket')));
        self::assertSame([], $this->ids(self::words('poncho')));
    }
}
