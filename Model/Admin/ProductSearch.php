<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Admin;

use Genaker\PgSearch\Model\Db;
use Genaker\PgSearch\Model\Index\Store;
use Genaker\PgSearch\Model\Text\Words;
use Genaker\PgSearch\Model\Vector\Settings;
use Magento\CatalogSearch\Model\Indexer\Fulltext;
use Magento\Elasticsearch\SearchAdapter\SearchIndexNameResolver;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Products for the words that an admin types above the grid of products. Magento reads every name and description of
 * the shop for that. The search index has the same words ready, also of the products that customers do not see.
 */
class ProductSearch
{
    private const PATH = 'catalog/search/postgres_admin_search';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Db $db,
        private readonly Store $store,
        private readonly Words $words,
        private readonly SearchIndexNameResolver $names,
        private readonly StoreManagerInterface $stores,
        private readonly Settings $settings,
        private readonly ScopeConfigInterface $config,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @return int[]|null Ids of products, null when Magento has to search itself: the index is not there, or it knows
     * no product with these words. Magento also finds a part from the middle of a word.
     */
    public function find(string $text): ?array
    {
        $words = $this->words->split($text);
        if (!$words || !$this->settings->isSearchEngine() || !$this->config->isSetFlag(self::PATH)) {
            return null;
        }
        try {
            $ids = $this->inSearchIndex($words);
        } catch (\PDOException $e) {
            // The admin has to find products also while the search database is away
            $this->logger->critical($e);
            return null;
        }
        return $ids ? array_values(array_unique(array_merge($ids, $this->withSku(trim($text))))) : null;
    }

    /**
     * Products with all the words, in any order. The last word may be only begun
     *
     * @param string[] $words
     * @return int[]
     */
    private function inSearchIndex(array $words): array
    {
        $selects = $params = [];
        foreach ($this->stores->getStores() as $view) {
            $index = $this->store->resolve($this->names->getIndexName($view->getId(), Fulltext::INDEXER_ID));
            if (empty($index['meta']['hidden'])) {
                // Without the hidden products of one store view the list would look complete and would not be
                return [];
            }
            $selects[] = sprintf('SELECT abs(id) FROM "%s" WHERE fts @@ to_tsquery(?::regconfig, ?)', $index['text']);
            array_push($params, (string)($index['meta']['cfg'] ?? 'simple'), implode(' & ', $words) . ':*');
        }
        return $selects
            ? array_map('intval', array_column($this->db->rows(implode(' UNION ', $selects), $params), 0))
            : [];
    }

    /**
     * A product that was saved a moment ago can still wait for the indexer
     *
     * @return int[]
     */
    private function withSku(string $sku): array
    {
        $connection = $this->resource->getConnection();
        return array_map('intval', $connection->fetchCol(
            $connection->select()->from($this->resource->getTableName('catalog_product_entity'), 'entity_id')->where('sku = ?', $sku)
        ));
    }
}
