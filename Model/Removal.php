<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model;

use Genaker\PgSearch\Model\Indexer\ProductLinks;
use Genaker\PgSearch\Model\Links\Generator;
use Genaker\PgSearch\Model\Vector\Settings;
use Magento\Framework\App\Cache\Type\Config as ConfigCache;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Indexer\IndexerRegistry;

/**
 * Takes everything that this module has saved out of the shop, so that the module can be switched off or deleted and
 * Magento's own search works as if it had never been there.
 */
class Removal
{
    private const ENGINE = 'catalog/search/engine';
    private const SETTINGS = ['catalog/search/postgres\_%', 'catalog/search/vector\_%', 'catalog/search/links\_%'];

    public function __construct(
        private readonly Db $db,
        private readonly Generator $links,
        private readonly Settings $settings,
        private readonly IndexerRegistry $indexers,
        private readonly ResourceConnection $resource,
        private readonly WriterInterface $config,
        private readonly TypeListInterface $caches
    ) {
    }

    /**
     * @param string $engine Search engine that takes over when the shop searches with this module
     * @return array{links: int, tables: int, settings: int} How much was removed
     */
    public function run(string $engine): array
    {
        // First the shop stops asking for the tables, and then they go
        $settings = $this->removeSettings();
        if ($this->settings->isSearchEngine()) {
            $this->config->save(self::ENGINE, $engine);
        }
        $this->caches->cleanType(ConfigCache::TYPE_IDENTIFIER);
        // Once the module is off, nobody can tell a generated link from one that a person made
        $links = $this->links->clear();
        $this->removeIndexer();
        return ['links' => $links, 'tables' => $this->removeTables(), 'settings' => $settings];
    }

    private function removeSettings(): int
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('core_config_data');
        $removed = 0;
        foreach (self::SETTINGS as $paths) {
            $removed += $connection->delete($table, ['path LIKE ?' => $paths]);
        }
        return $removed;
    }

    /**
     * Without this the triggers of "Update by Schedule" would go on writing down changes that nobody reads
     */
    private function removeIndexer(): void
    {
        $this->indexers->get(ProductLinks::ID)->setScheduled(false);
        $connection = $this->resource->getConnection();
        $connection->delete($this->resource->getTableName('indexer_state'), ['indexer_id = ?' => ProductLinks::ID]);
        $connection->delete($this->resource->getTableName('mview_state'), ['view_id = ?' => ProductLinks::ID]);
    }

    private function removeTables(): int
    {
        $tables = array_column($this->db->rows(
            "SELECT relname FROM pg_class WHERE relkind = 'r' AND relnamespace = current_schema()::regnamespace"
            . ' AND starts_with(relname, ?)',
            [$this->db->tableName('pgsearch_')]
        ), 0);
        if ($tables) {
            $this->db->run('DROP TABLE IF EXISTS "' . implode('", "', $tables) . '"');
        }
        return count($tables);
    }
}
