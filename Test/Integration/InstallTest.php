<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Integration;

use Genaker\PgSearch\Model\Client;
use Magento\AdvancedSearch\Model\Client\ClientResolver;
use Magento\Framework\Search\EngineResolverInterface;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

class InstallTest extends TestCase
{
    public function testMagentoIsInstalledWithoutAnotherSearchServer(): void
    {
        $objects = Bootstrap::getObjectManager();
        self::assertSame('postgres', $objects->get(EngineResolverInterface::class)->getCurrentSearchEngine());
        $client = $objects->get(ClientResolver::class)->create();
        self::assertInstanceOf(Client::class, $client);
        self::assertTrue($client->testConnection());
    }
}
