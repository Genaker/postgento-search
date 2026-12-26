<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Plugin;

use Genaker\PgSearch\Model\Index\HiddenProducts;
use Magento\CatalogSearch\Model\Indexer\Fulltext;
use Magento\Store\Model\StoreDimensionProvider;

/**
 * After some products were indexed. A full reindex adds the hidden products before it puts the new index in place
 */
class IndexHiddenProducts
{
    public function __construct(private readonly HiddenProducts $products)
    {
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundExecuteByDimensions(
        Fulltext $subject,
        callable $proceed,
        array $dimensions,
        ?\Traversable $entityIds = null
    ): void {
        if ($entityIds === null) {
            $proceed($dimensions);
            return;
        }
        $ids = iterator_to_array($entityIds, false);
        $proceed($dimensions, new \ArrayIterator($ids));
        $this->products->update((int)$dimensions[StoreDimensionProvider::DIMENSION_NAME]->getValue(), $ids);
    }
}
