<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Links;

use Genaker\PgSearch\Model\Vector\Settings;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Indexer\CacheContextFactory;

class Generator
{
    private const BATCH = 100;

    public function __construct(
        private readonly Candidates $candidates,
        private readonly Chooser $chooser,
        private readonly Writer $writer,
        private readonly Settings $settings,
        private readonly ResourceConnection $resource,
        private readonly CacheContextFactory $cacheContextFactory,
        private readonly ManagerInterface $events
    ) {
    }

    /**
     * @param int[] $products Only these products, or all that have a vector when empty
     * @return array{products: int, changed: int}
     */
    public function run(array $products = []): array
    {
        $limits = $this->settings->linkLimits();
        $levels = $this->categoryLevels();
        $done = [];
        $changed = 0;
        foreach ($this->candidates->indexes() as $index) {
            $last = 0;
            while ($ids = $this->candidates->next($index, $last, self::BATCH, $products)) {
                $last = end($ids);
                // Links are the same for all stores, so the first store that sells the product decides
                $ids = array_values(array_filter($ids, static fn (int $id) => !isset($done[$id])));
                if (!$ids) {
                    continue;
                }
                $chosen = [];
                foreach ($this->candidates->find($index, $ids, $levels) as $id => $found) {
                    $chosen[$id] = $this->chooser->choose($found, $limits);
                }
                $saved = $this->writer->save($chosen, $limits);
                $this->refreshPages($saved);
                $changed += count($saved);
                $done += array_fill_keys($ids, true);
            }
        }
        return ['products' => count($done), 'changed' => $changed];
    }

    public function clear(): int
    {
        return $this->writer->clear();
    }

    /**
     * @return array<int, int> Category id => how deep it is in the tree
     */
    private function categoryLevels(): array
    {
        $connection = $this->resource->getConnection();
        return array_map('intval', $connection->fetchPairs(
            $connection->select()->from($this->resource->getTableName('catalog_category_entity'), ['entity_id', 'level'])
        ));
    }

    private function refreshPages(array $products): void
    {
        if ($products) {
            $context = $this->cacheContextFactory->create();
            $context->registerEntities(Product::CACHE_TAG, $products);
            $this->events->dispatch('clean_cache_by_tags', ['object' => $context]);
        }
    }
}
