<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Plugin;

use Genaker\PgSearch\Model\Indexer\Batch\ProductFacts;
use Genaker\PgSearch\Model\Vector\Settings;
use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogSearch\Model\Indexer\Fulltext\Action\DataProvider;
use Magento\CatalogSearch\Model\Indexer\Plugin\StockedProductsFilterPlugin;

/**
 * Leaves products that are out of stock out of the index, as Magento's StockedProductsFilterPlugin, whose place this
 * takes, but without a statement for each product. With another search engine Magento's plugin does the work.
 */
class InStockProducts
{
    public function __construct(
        private readonly StockConfigurationInterface $stockConfiguration,
        private readonly ProductFacts $facts,
        private readonly Settings $settings,
        private readonly StockedProductsFilterPlugin $magento
    ) {
    }

    public function beforePrepareProductIndex(
        DataProvider $subject,
        array $indexData,
        array $productData,
        int $storeId
    ): array {
        if (!$this->settings->isSearchEngine()) {
            return $this->magento->beforePrepareProductIndex($subject, $indexData, $productData, $storeId);
        }
        if (!$this->stockConfiguration->isShowOutOfStock($storeId)) {
            $indexData = array_intersect_key($indexData, $this->facts->inStock(array_keys($indexData)));
        }
        return [$indexData, $productData, $storeId];
    }
}
