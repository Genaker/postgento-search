<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Index;

use Genaker\PgSearch\Model\Index\SearchWeights;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;

class SearchWeightsTest extends TestCase
{
    private function weights(array $attributes, bool $installed = true): SearchWeights
    {
        $select = $this->createStub(Select::class);
        foreach (['from', 'join', 'columns', 'where'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('isTableExists')->willReturn($installed);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchPairs')->willReturn($attributes);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        return new SearchWeights($resource);
    }

    public function testFourClassesForAnyNumberOfWeights(): void
    {
        $assigned = $this->weights(['sku' => '10', 'name' => '5', 'color' => '4', 'brand' => '2', 'note' => '1'])
            ->assign(['name', 'sku', 'color_value', 'brand', 'note']);
        self::assertSame(['name' => 'B', 'sku' => 'A', 'color_value' => 'C', 'brand' => 'D', 'note' => 'D'], $assigned['classes']);
        self::assertEqualsWithDelta(['A' => 1.0, 'B' => 0.5, 'C' => 0.4, 'D' => 0.15], $assigned['weights'], 0.0001);
    }

    public function testBeforeMagentoIsInstalledAllFieldsAreEqual(): void
    {
        self::assertSame(['name' => 'A', 'sku' => 'A'], $this->weights([], false)->assign(['name', 'sku'])['classes']);
        self::assertSame([], $this->weights([])->assign([])['classes']);
    }
}
