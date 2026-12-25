<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Indexer\Batch;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\CatalogInventory\Api\Data\StockStatusInterface;
use Magento\CatalogInventory\Api\StockStatusCriteriaInterfaceFactory;
use Magento\CatalogInventory\Api\StockStatusRepositoryInterface;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

/**
 * Stock status and visibility of the products that the search indexer works on. Magento reads them with statements for
 * each product, which took more than half of a full reindex. Here they are read once for the whole batch.
 */
class ProductFacts implements ResetAfterRequestInterface
{
    /** @var int[] */
    private array $batch = [];

    /** @var array<int, bool> */
    private array $inStock = [];

    /** @var array<int, array<int, array{link: int, visibility: int|null}>> Store => product => what is known */
    private array $visibility = [];

    public function __construct(
        private readonly StockStatusRepositoryInterface $stockStatuses,
        private readonly StockStatusCriteriaInterfaceFactory $stockCriteria,
        private readonly ResourceConnection $resource,
        private readonly EavConfig $eavConfig,
        private readonly MetadataPool $metadata
    ) {
    }

    /**
     * @inheritDoc
     */
    public function _resetState(): void
    {
        $this->startBatch([]);
    }

    /**
     * @param array $productIds Ids, or lists of ids, of the products that the indexer takes next
     */
    public function startBatch(array $productIds): void
    {
        $ids = [];
        array_walk_recursive($productIds, static function ($id) use (&$ids): void {
            $ids[(int)$id] = (int)$id;
        });
        $this->batch = array_values($ids);
        $this->inStock = $this->visibility = [];
    }

    /**
     * @param int[] $productIds
     * @return array<int, true> Products from the list that are in stock
     */
    public function inStock(array $productIds): array
    {
        $unknown = array_filter($productIds, fn ($id) => !isset($this->inStock[$id]));
        if ($unknown) {
            $ids = $this->withBatch($unknown, $this->inStock);
            $criteria = $this->stockCriteria->create();
            $criteria->setProductsFilter($ids);
            $this->inStock += array_fill_keys($ids, false);
            foreach ($this->stockStatuses->getList($criteria)->getItems() as $id => $status) {
                $this->inStock[$id] = $status->getStockStatus() == StockStatusInterface::STATUS_IN_STOCK;
            }
        }
        return array_filter(array_intersect_key($this->inStock, array_flip($productIds)));
    }

    /**
     * @return array{link: int, visibility: int|null}|null The value of the link field and the visibility in a store
     */
    public function visibility(int $productId, int $storeId): ?array
    {
        if (!isset($this->visibility[$storeId]) || !array_key_exists($productId, $this->visibility[$storeId])) {
            $known = $this->visibility[$storeId] ?? [];
            $ids = $this->withBatch([$productId], $known);
            $this->visibility[$storeId] = $this->readVisibility($ids, $storeId) + $known + array_fill_keys($ids, null);
        }
        return $this->visibility[$storeId][$productId];
    }

    /**
     * @param int[] $productIds
     * @param array<int, mixed> $known
     * @return int[]
     */
    private function withBatch(array $productIds, array $known): array
    {
        return array_values(array_unique(array_merge(
            $productIds,
            array_diff($this->batch, array_keys($known))
        )));
    }

    /**
     * @param int[] $productIds
     * @return array<int, array{link: int, visibility: int|null}>
     */
    private function readVisibility(array $productIds, int $storeId): array
    {
        $attribute = $this->eavConfig->getAttribute(Product::ENTITY, ProductInterface::VISIBILITY);
        $link = $this->metadata->getMetadata(ProductInterface::class)->getLinkField();
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(['e' => $this->resource->getTableName('catalog_product_entity')], ['entity_id', 'link' => $link])
            ->joinLeft(
                ['v' => $attribute->getBackendTable()],
                $connection->quoteInto('v.' . $link . ' = e.' . $link . ' AND v.attribute_id = ?', (int)$attribute->getId())
                . $connection->quoteInto(' AND v.store_id IN (?)', array_unique([0, $storeId])),
                ['value', 'store_id']
            )
            ->where('e.entity_id IN (?)', $productIds, \Zend_Db::INT_TYPE)
            ->order('v.store_id ASC');
        $found = [];
        foreach ($connection->fetchAll($select) as $row) {
            // The default value comes first, and the value of the store replaces it
            $found[(int)$row['entity_id']] = [
                'link' => (int)$row['link'],
                'visibility' => $row['value'] === null ? null : (int)$row['value'],
            ];
        }
        return $found;
    }
}
