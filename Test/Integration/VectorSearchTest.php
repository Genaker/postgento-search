<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Integration;

use Genaker\PgSearch\Console\Command\VectorizeCommand;
use Genaker\PgSearch\Cron\Vectorize;
use Genaker\PgSearch\Model\Vector\Vectorizer;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\Framework\Exception\LocalizedException;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DbIsolation;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[
    DbIsolation(false),
    DataFixture(ProductFixture::class, ['name' => 'Fleece Jacket', 'sku' => 'pgs-jacket', 'price' => 50], 'jacket'),
    DataFixture(ProductFixture::class, ['name' => 'Water Bottle', 'sku' => 'pgs-bottle', 'price' => 10], 'bottle'),
    DataFixture(ProductFixture::class, ['name' => 'Laptop Backpack', 'sku' => 'pgs-pack', 'price' => 70], 'backpack'),
]
class VectorSearchTest extends VectorTestCase
{
    private function change(string $fixture, array $data): void
    {
        $products = $this->objects->create(ProductRepositoryInterface::class);
        $product = $products->getById($this->id($fixture), true);
        $products->save($product->addData($data));
    }

    public function testSwitchedOffNothingIsSent(): void
    {
        $this->reindex();
        self::assertSame([], $this->search('cold outside'));
        self::assertSame([$this->id('jacket')], $this->search('fleece'));
        $this->objects->create(Vectorize::class)->execute();
        self::assertSame([[], []], [$this->ai->requests, $this->ai->queries]);
        $command = new CommandTester($this->objects->create(VectorizeCommand::class));
        self::assertSame(Command::FAILURE, $command->execute([]));
        self::assertStringContainsString('vector_enabled', $command->getDisplay());
    }

    public function testProductIsFoundByItsMeaning(): void
    {
        $this->setting('vector_enabled', '1');
        $this->reindex();
        self::assertSame([], $this->search('cold outside'), 'there are no vectors yet');
        self::assertSame(3, $this->vectorize());
        self::assertSame([$this->id('jacket')], $this->search('cold outside'));
        self::assertSame([$this->id('jacket')], $this->search('Cold  OUTSIDE'));
        self::assertCount(1, $this->ai->queries, 'the vector of the same text is kept in the cache');
        self::assertEqualsCanonicalizing(
            [$this->id('bottle'), $this->id('jacket')],
            $this->search('bottle for cold days'),
            'found by words and by meaning'
        );
        self::assertSame([], $this->search('24-MB01'));
        self::assertNotContains('24-mb01', $this->ai->queries, 'an article number is not sent');
    }

    public function testOnlyANewTextCostsMoney(): void
    {
        $this->setting('vector_enabled', '1');
        $this->reindex();
        $this->vectorize();
        $this->ai->requests = [];

        $this->reindex();
        $this->change('jacket', ['price' => 45]);
        self::assertSame(0, $this->vectorize());
        self::assertSame([], $this->ai->requests, 'a reindex and a new price');

        $this->change('jacket', ['name' => 'Warm Hoodie']);
        self::assertSame(1, $this->vectorize());
        self::assertSame([['warm hoodie']], $this->ai->requests);

        self::assertSame(4, $this->vectorCount());
        self::assertSame(1, $this->objects->create(Vectorizer::class)->clean(), 'the vector of the old name');
        self::assertSame(3, $this->vectorCount());
    }

    public function testVectorsAreNotDeletedWhenTheIndexDoesNotKnowWhichAreNeeded(): void
    {
        $this->setting('vector_enabled', '1');
        $this->reindex();
        $this->vectorize();
        $this->setting('vector_enabled', '0');
        $this->reindex();
        try {
            $this->objects->create(Vectorizer::class)->clean();
            self::fail('It must ask for a reindex.');
        } catch (LocalizedException $e) {
            self::assertStringContainsString('Reindex', $e->getMessage());
        }
        self::assertSame(3, $this->vectorCount());
    }

    public function testAnotherIndexFindsTheSameAndSendsNothing(): void
    {
        $this->setting('vector_enabled', '1');
        $this->reindex();
        $this->vectorize();
        $this->ai->requests = [];
        foreach (['precise' => '_ih', 'compact' => '_ib'] as $kind => $suffix) {
            $this->setting('vector_index', $kind);
            $this->vectorize(0);
            $indexes = $this->db->rows(
                'SELECT indexrelid::regclass::text FROM pg_index WHERE indrelid = ?::regclass AND NOT indisprimary',
                ['"' . $this->vectors() . '"']
            );
            self::assertSame([[$this->vectors() . $suffix]], $indexes);
            self::assertSame([$this->id('jacket')], $this->search('cold outside'), $kind);
        }
        self::assertSame([], $this->ai->requests);
        self::assertSame(3, $this->vectorCount());
    }

    public function testLimitAndSizeOfARequest(): void
    {
        $this->setting('vector_enabled', '1');
        $this->setting('vector_batch', '2');
        $this->reindex();
        $command = new CommandTester($this->objects->create(VectorizeCommand::class));
        $command->execute(['--products' => (string)$this->id('backpack')]);
        self::assertSame([['laptop backpack']], $this->ai->requests);
        $command->execute(['--limit' => '1']);
        self::assertStringContainsString('Vectors made: 1', $command->getDisplay());
        $this->change('jacket', ['name' => 'Fleece Jacket 2']);
        $this->change('backpack', ['name' => 'Laptop Backpack 2']);
        $this->ai->requests = [];
        $this->objects->create(Vectorize::class)->execute();
        self::assertSame([2, 1], array_map('count', $this->ai->requests));
    }

    public function testOnlyTheAllowedLengthIsSent(): void
    {
        $this->setting('vector_enabled', '1');
        $this->setting('vector_text_length', '10');
        $this->reindex();
        $this->vectorize();
        $sent = array_merge(...$this->ai->requests);
        sort($sent);
        self::assertSame(['fleece jac', 'laptop bac', 'water bott'], $sent);
    }

    public function testShopSearchesByWordsWhileTheServiceIsDown(): void
    {
        $this->setting('vector_enabled', '1');
        $this->reindex();
        $this->vectorize();
        $this->ai->isDown = true;
        self::assertSame([$this->id('jacket')], $this->search('fleece'));
        self::assertSame([], $this->search('cold outside'));
    }
}
