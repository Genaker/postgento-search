<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Plugin;

use Genaker\PgSearch\Model\Indexer\Batch\ProductFacts;
use Genaker\PgSearch\Model\Vector\Settings;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product\Visibility;
use Magento\CatalogSearch\Model\Indexer\Fulltext\Action\DataProvider;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\GetStoreSpecificProductChildIds;
use Magento\ConfigurableProduct\Plugin\CatalogSearch\Model\Indexer\Fulltext\Action\DataProvider\GetProductChildIds;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Leaves only the variants of the website in a configurable product, as Magento's GetProductChildIds plugin, whose
 * place this takes. That one loads the whole product to learn its visibility. With another search engine it still does
 * the work.
 */
class ConfigurableChildren
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly GetStoreSpecificProductChildIds $childIds,
        private readonly Visibility $visibility,
        private readonly MetadataPool $metadata,
        private readonly ProductFacts $facts,
        private readonly Settings $settings,
        private readonly GetProductChildIds $magento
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
        if ($productData['type_id'] === Configurable::TYPE_CODE) {
            // Magento takes the visibility in the current store here, not in the one that is being indexed
            $product = $this->facts->visibility((int)$productData['entity_id'], (int)$this->stores->getStore()->getId());
            if ($product !== null && in_array($product['visibility'], $this->visibility->getVisibleInSiteIds(), true)) {
                $children = $this->childIds->process(
                    [$this->metadata->getMetadata(ProductInterface::class)->getLinkField() => $product['link']],
                    (int)$this->stores->getStore($storeId)->getWebsiteId()
                );
                if ($children) {
                    $children[] = $productData['entity_id'];
                    $indexData = array_intersect_key($indexData, array_flip($children));
                }
            }
        }
        return [$indexData, $productData, $storeId];
    }
}
