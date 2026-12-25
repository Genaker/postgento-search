<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Index;

use Genaker\PgSearch\Model\Db;
use Genaker\PgSearch\Model\Index\Ranking;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\TestCase;

class RankingTest extends TestCase
{
    public function testImportantFieldsAreRepeated(): void
    {
        $ranking = new Ranking($this->createMock(Db::class), $this->createMock(ScopeConfigInterface::class));
        $row = ['a' => 'sku', 'b' => 'name', 'c' => 'text', 'd' => ''];
        self::assertSame('sku sku sku name name text', $ranking->body($row, ['A' => 1.0, 'B' => 0.6, 'C' => 0.1]));
    }

    public function testConfigurationSwitchesTheExtensionOff(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn('builtin');
        $db = $this->createMock(Db::class);
        $db->expects(self::never())->method('value');
        self::assertFalse((new Ranking($db, $config))->isAvailable());
    }

    public function testWorksWithoutTheExtension(): void
    {
        $db = $this->createMock(Db::class);
        $db->method('value')->willReturn(false);
        self::assertFalse((new Ranking($db, $this->createMock(ScopeConfigInterface::class)))->isAvailable());
    }
}
