<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Indexer\Batch;

use Genaker\PgSearch\Model\Indexer\Batch\ProductFacts;
use Magento\CatalogInventory\Api\Data\StockStatusCollectionInterface;
use Magento\CatalogInventory\Api\Data\StockStatusInterface;
use Magento\CatalogInventory\Api\StockStatusCriteriaInterface;
use Magento\CatalogInventory\Api\StockStatusCriteriaInterfaceFactory;
use Magento\CatalogInventory\Api\StockStatusRepositoryInterface;
use Magento\Eav\Model\Config;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use PHPUnit\Framework\TestCase;

class ProductFactsTest extends TestCase
{
    /**
     * In a long-running process the next request must read the stock again and not the batch of the previous one.
     */
    public function testNothingIsKeptAfterRequest(): void
    {
        $asked = [];
        $criteria = $this->createMock(StockStatusCriteriaInterface::class);
        $criteria->method('setProductsFilter')->willReturnCallback(function ($ids) use (&$asked): void {
            $asked[] = $ids;
        });
        $factory = $this->createMock(StockStatusCriteriaInterfaceFactory::class);
        $factory->method('create')->willReturn($criteria);
        $status = $this->createMock(StockStatusInterface::class);
        $status->method('getStockStatus')->willReturn(StockStatusInterface::STATUS_IN_STOCK);
        $statuses = $this->createMock(StockStatusCollectionInterface::class);
        $statuses->method('getItems')->willReturn([1 => $status]);
        $repository = $this->createMock(StockStatusRepositoryInterface::class);
        $repository->method('getList')->willReturn($statuses);
        $facts = new ProductFacts(
            $repository,
            $factory,
            $this->createMock(ResourceConnection::class),
            $this->createMock(Config::class),
            $this->createMock(MetadataPool::class)
        );

        $facts->startBatch([1, 2]);
        $this->assertSame([1 => true], $facts->inStock([1]));
        $facts->_resetState();
        $facts->inStock([1]);

        $this->assertSame([[1, 2], [1]], $asked);
    }
}
