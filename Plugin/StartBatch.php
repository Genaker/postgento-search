<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Plugin;

use Genaker\PgSearch\Model\Indexer\Batch\ProductFacts;
use Magento\CatalogSearch\Model\Indexer\Fulltext\Action\DataProvider;

/**
 * Magento reads the attributes of a whole batch before it goes through its products one by one. That call names them.
 */
class StartBatch
{
    public function __construct(private readonly ProductFacts $facts)
    {
    }

    /**
     * @param int|string $storeId
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function beforeGetProductAttributes(DataProvider $subject, $storeId, array $productIds): void
    {
        $this->facts->startBatch($productIds);
    }
}
