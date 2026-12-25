<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Vector;

use Genaker\PgSearch\Api\EmbeddingProviderInterface;
use Genaker\PgSearch\Cron\Vectorize;
use Genaker\PgSearch\Model\Index\Store;
use Genaker\PgSearch\Model\Indexer\ProductLinks;
use Genaker\PgSearch\Model\Vector\ProviderPool;
use Genaker\PgSearch\Model\Vector\Settings;
use Genaker\PgSearch\Model\Vector\Vectorizer;
use Genaker\PgSearch\Model\Vector\VectorTable;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Indexer\IndexerInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use PHPUnit\Framework\TestCase;

class VectorizerTest extends TestCase
{
    private function settings(array $values): Settings
    {
        $settings = $this->createStub(Settings::class);
        foreach ($values + ['needsVectors' => true, 'provider' => 'ai', 'space' => 's', 'batch' => 2] as $method => $value) {
            $settings->method($method)->willReturn($value);
        }
        return $settings;
    }

    private function vectorizer(array $settings, EmbeddingProviderInterface $ai, VectorTable $table, IndexerRegistry $indexers): Vectorizer
    {
        $store = $this->createStub(Store::class);
        $store->method('liveIndexes')->willReturn([['table' => 't', 'text' => 't_x', 'meta' => ['vector' => true]]]);
        return new Vectorizer($this->settings($settings), new ProviderPool(['ai' => $ai]), $table, $store, $indexers);
    }

    /**
     * @param string[] $texts Hash => text of the products without a vector
     */
    private function table(array &$texts): VectorTable
    {
        $table = $this->createStub(VectorTable::class);
        $table->method('missing')->willReturnCallback(
            static function ($index, $space, $visible, $products, int $limit) use (&$texts) {
                return array_slice($texts, 0, $limit, true);
            }
        );
        $table->method('save')->willReturnCallback(static function (string $space, array $vectors) use (&$texts) {
            $texts = array_diff_key($texts, $vectors);
        });
        return $table;
    }

    public function testLinksAreMadeOnceAfterTheLastVector(): void
    {
        $texts = ['a' => 'A', 'b' => 'B', 'c' => 'C'];
        $ai = $this->createStub(EmbeddingProviderInterface::class);
        $ai->method('embedDocuments')->willReturnCallback(static fn (array $t) => array_fill(0, count($t), [1.0]));
        $indexer = $this->createMock(IndexerInterface::class);
        $indexer->expects(self::once())->method('invalidate');
        $indexers = $this->createStub(IndexerRegistry::class);
        $indexers->method('get')->willReturnMap([[ProductLinks::ID, $indexer]]);
        $vectorizer = $this->vectorizer(['isLinksEnabled' => true], $ai, $this->table($texts), $indexers);
        self::assertSame(2, $vectorizer->run(2), 'not everything is made yet');
        self::assertSame(1, $vectorizer->run(100));
        self::assertSame(0, $vectorizer->run(100), 'nothing new, so no new links');
    }

    public function testVectorsAreNotGivenToWrongProducts(): void
    {
        $texts = ['a' => 'A', 'b' => 'B'];
        $ai = $this->createStub(EmbeddingProviderInterface::class);
        $ai->method('embedDocuments')->willReturn([[1.0]]);
        try {
            $this->vectorizer([], $ai, $this->table($texts), $this->createStub(IndexerRegistry::class))->run(10);
            self::fail('One vector for two texts must be an error.');
        } catch (LocalizedException $e) {
            self::assertStringContainsString('1 vectors for 2 texts', $e->getMessage());
        }
        self::assertCount(2, $texts, 'nothing is saved');
    }

    public function testCronSpendsNothingWhenItMayNot(): void
    {
        $vectorizer = $this->createMock(Vectorizer::class);
        $vectorizer->expects(self::once())->method('run')->with(500);
        (new Vectorize($this->settings(['needsVectors' => false, 'perRun' => 500]), $vectorizer))->execute();
        (new Vectorize($this->settings(['perRun' => 0]), $vectorizer))->execute();
        (new Vectorize($this->settings(['perRun' => 500]), $vectorizer))->execute();
    }
}
