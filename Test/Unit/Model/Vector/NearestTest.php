<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Vector;

use Genaker\PgSearch\Api\EmbeddingProviderInterface;
use Genaker\PgSearch\Model\Vector\Nearest;
use Genaker\PgSearch\Model\Vector\ProviderPool;
use Genaker\PgSearch\Model\Vector\Settings;
use Genaker\PgSearch\Model\Vector\VectorTable;
use Magento\Framework\App\CacheInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class NearestTest extends TestCase
{
    private const INDEX = ['table' => 't', 'text' => 't_x', 'meta' => ['vector' => true]];

    private function nearest(EmbeddingProviderInterface $provider, bool $enabled = true, ?LoggerInterface $log = null): Nearest
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('isEnabled')->willReturn($enabled);
        $settings->method('provider')->willReturn('ai');
        $settings->method('space')->willReturn('s');
        $table = $this->createStub(VectorTable::class);
        $table->method('exists')->willReturn(true);
        $table->method('nearest')->willReturn([5 => 0.9, 3 => 0.8]);
        return new Nearest(
            $settings,
            new ProviderPool(['ai' => $provider]),
            $table,
            $this->createStub(CacheInterface::class),
            $log ?? $this->createStub(LoggerInterface::class)
        );
    }

    public function testAsksTheServiceOncePerText(): void
    {
        $provider = $this->createMock(EmbeddingProviderInterface::class);
        $provider->expects(self::once())->method('embedQuery')->willReturn([0.1]);
        $nearest = $this->nearest($provider);
        self::assertSame([5, 3], $nearest->find(self::INDEX, 'Warm  Clothes'));
        self::assertSame([5, 3], $nearest->find(self::INDEX, 'warm clothes'));
    }

    public function testNothingIsSentWhenSwitchedOffOrForAnArticleNumber(): void
    {
        $provider = $this->createMock(EmbeddingProviderInterface::class);
        $provider->expects(self::never())->method('embedQuery');
        self::assertSame([], $this->nearest($provider, false)->find(self::INDEX, 'warm clothes'));
        self::assertSame([], $this->nearest($provider)->find(self::INDEX, '24-MB01'));
        self::assertSame([], $this->nearest($provider)->find(['meta' => []] + self::INDEX, 'warm clothes'));
    }

    public function testBrokenServiceLeavesTheSearchByWords(): void
    {
        $provider = $this->createStub(EmbeddingProviderInterface::class);
        $provider->method('embedQuery')->willThrowException(new \RuntimeException('timeout'));
        $log = $this->createMock(LoggerInterface::class);
        $log->expects(self::once())->method('error');
        self::assertSame([], $this->nearest($provider, true, $log)->find(self::INDEX, 'warm clothes'));
    }
}
