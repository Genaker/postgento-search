<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Integration;

use Genaker\PgSearch\Model\Client;
use Genaker\PgSearch\Model\Db;
use Genaker\PgSearch\Model\Query\Executor;
use Genaker\PgSearch\Model\Vector\ProviderPool;
use Genaker\PgSearch\Model\Vector\Settings;
use Genaker\PgSearch\Model\Vector\Vectorizer;
use Genaker\PgSearch\Test\Integration\Stub\FakeAi;
use Magento\Elasticsearch\SearchAdapter\SearchIndexNameResolver;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\ObjectManager\ObjectManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\TestFramework\Fixture\DataFixtureStorage;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

abstract class VectorTestCase extends TestCase
{
    protected ObjectManagerInterface $objects;
    protected DataFixtureStorage $fixtures;
    protected FakeAi $ai;
    protected Db $db;

    protected function setUp(): void
    {
        $this->objects = Bootstrap::getObjectManager();
        $this->fixtures = DataFixtureStorageManager::getStorage();
        $this->db = $this->objects->get(Db::class);
        if (!$this->db->value("SELECT 1 FROM pg_extension WHERE extname = 'vector'")) {
            self::markTestSkipped('The test database has no pgvector: CREATE EXTENSION vector.');
        }
        $this->ai = new FakeAi();
        $this->forgetObjects();
        $this->objects->addSharedInstance(new ProviderPool(['fake' => $this->ai]), ProviderPool::class);
        $this->setting('vector_provider', 'fake');
        $this->setting('vector_dimensions', (string)FakeAi::DIMENSIONS);
        $this->objects->get(CacheInterface::class)->clean();
        $this->dropVectors();
    }

    protected function tearDown(): void
    {
        if (isset($this->ai)) {
            $this->dropVectors();
            $this->objects->get(MutableScopeConfigInterface::class)->clean();
            $this->forgetObjects();
        }
    }

    /**
     * Objects of this module that were made earlier keep the real AI services
     */
    private function forgetObjects(): void
    {
        $made = (new \ReflectionProperty(ObjectManager::class, '_sharedInstances'))->getValue($this->objects);
        foreach (array_keys($made) as $name) {
            if (str_starts_with(ltrim($name, '\\'), 'Genaker\PgSearch\\')) {
                $this->objects->removeSharedInstance($name);
            }
        }
    }

    protected function setting(string $name, string $value): void
    {
        $this->objects->get(MutableScopeConfigInterface::class)->setValue('catalog/search/' . $name, $value);
    }

    protected function vectors(): string
    {
        return $this->db->tableName('pgsearch_vector_' . $this->objects->get(Settings::class)->space());
    }

    protected function vectorCount(): int
    {
        return (int)$this->db->value(sprintf('SELECT count(*) FROM "%s"', $this->vectors()));
    }

    protected function id(string $fixture): int
    {
        return (int)$this->fixtures->get($fixture)->getId();
    }

    protected function reindex(string $indexer = 'catalogsearch_fulltext'): void
    {
        $this->objects->get(IndexerRegistry::class)->get($indexer)->reindexAll();
    }

    protected function vectorize(int $limit = 100): int
    {
        return $this->objects->create(Vectorizer::class)->run($limit);
    }

    /**
     * @return int[] What a customer finds on a new page
     */
    protected function search(string $text): array
    {
        $this->objects->get(Executor::class)->forget();
        $answer = $this->objects->create(Client::class)->query([
            'index' => $this->objects->get(SearchIndexNameResolver::class)->getIndexName(1, 'catalogsearch_fulltext'),
            'body' => ['query' => ['bool' => [
                'should' => [['match' => ['_search' => ['query' => $text]]]], 'minimum_should_match' => 1,
            ]]],
        ]);
        return array_map('intval', array_column($answer['hits']['hits'], '_id'));
    }

    private function dropVectors(): void
    {
        $this->db->run(sprintf('DROP TABLE IF EXISTS "%s"', $this->vectors()));
    }
}
