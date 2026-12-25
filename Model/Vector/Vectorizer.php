<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Vector;

use Genaker\PgSearch\Model\Index\Store;
use Genaker\PgSearch\Model\Indexer\ProductLinks;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Indexer\IndexerRegistry;

/**
 * Makes the vectors that are missing. It works apart from the indexer, so a slow or broken AI service never delays
 * prices and stock in the search.
 */
class Vectorizer
{
    public function __construct(
        private readonly Settings $settings,
        private readonly ProviderPool $providers,
        private readonly VectorTable $table,
        private readonly Store $store,
        private readonly IndexerRegistry $indexers
    ) {
    }

    /**
     * @param int $limit How many texts to send at most
     * @param int[] $products Only these products, or all when empty
     * @return int How many vectors were made
     */
    public function run(int $limit, array $products = []): int
    {
        if (!$this->settings->needsVectors()) {
            throw new LocalizedException(
                __(
                    'Vectors are switched off: catalog/search/vector_products, catalog/search/links_enabled and'
                    . ' catalog/search/vector_enabled, which needs the PostgreSQL search engine.'
                )
            );
        }
        $space = $this->settings->space();
        $provider = $this->providers->get($this->settings->provider());
        $this->table->create($space);
        $made = 0;
        foreach ($this->store->liveIndexes() as $index) {
            if (empty($index['meta']['vector'])) {
                continue;
            }
            $visibility = $this->store->dictionary($index['table'])['visibility'] ?? [];
            $visible = array_values(array_intersect_key($visibility, ['3' => 1, '4' => 1]));
            while ($made < $limit) {
                $texts = $this->table->missing($index, $space, $visible, $products, min($this->settings->batch(), $limit - $made));
                if (!$texts) {
                    break;
                }
                $vectors = $provider->embedDocuments(
                    array_values($texts),
                    $this->settings->model(),
                    $this->settings->dimensions(),
                    $this->settings->apiKey()
                );
                if (count($vectors) !== count($texts)) {
                    throw new LocalizedException(
                        __('The AI service returned %1 vectors for %2 texts.', count($vectors), count($texts))
                    );
                }
                $this->table->save($space, array_combine(array_keys($texts), $vectors));
                $made += count($texts);
            }
        }
        if ($made > 0 && $made < $limit && !$products && $this->settings->isLinksEnabled()) {
            // The last vectors are made, so cron can now generate the product links once instead of after every part
            $this->indexers->get(ProductLinks::ID)->invalidate();
        }
        return $made;
    }

    /**
     * @return int How many vectors no product needs any more, for example after its text was changed; they are deleted
     */
    public function clean(): int
    {
        $space = $this->settings->space();
        $indexes = $this->store->liveIndexes();
        foreach ($indexes as $index) {
            if (empty($index['meta']['vector'])) {
                // It was indexed while vectors were off, so it cannot tell which of them are needed
                throw new LocalizedException(__('Reindex Catalog Search first: an index has no texts for vectors.'));
            }
        }
        return $indexes && $this->table->exists($space) ? $this->table->removeUnused($space, $indexes) : 0;
    }
}
