<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Integration;

use Genaker\PgSearch\Console\Command\LinksCommand;
use Genaker\PgSearch\Console\Command\RemoveCommand;
use Genaker\PgSearch\Model\Indexer\ProductLinks;
use Genaker\PgSearch\Model\Links\Generator;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Test\Fixture\Category as CategoryFixture;
use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Registry;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DbIsolation;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Three jackets at 40, 50 and 60, one at 500, and a bottle of another category that has a little to do with them
 */
#[
    DbIsolation(false),
    DataFixture(CategoryFixture::class, as: 'jackets'),
    DataFixture(CategoryFixture::class, as: 'drinks'),
    DataFixture(ProductFixture::class, ['name' => 'Jacket', 'price' => 50, 'category_ids' => ['$jackets.id$']], 'jacket'),
    DataFixture(ProductFixture::class, ['name' => 'Fleece jacket', 'price' => 60, 'category_ids' => ['$jackets.id$']], 'better'),
    DataFixture(ProductFixture::class, ['name' => 'Warm jacket', 'price' => 40, 'category_ids' => ['$jackets.id$']], 'cheaper'),
    DataFixture(ProductFixture::class, ['name' => 'Fleece jacket warm', 'price' => 500, 'category_ids' => ['$jackets.id$']], 'luxury'),
    DataFixture(ProductFixture::class, ['name' => 'Bottle for cold days', 'price' => 10, 'category_ids' => ['$drinks.id$']], 'bottle'),
]
class ProductLinksTest extends VectorTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->setting('links_enabled', '1');
        $this->reindex();
        $this->vectorize();
    }

    protected function tearDown(): void
    {
        if (isset($this->ai)) {
            $this->objects->create(Generator::class)->clear();
        }
        parent::tearDown();
    }

    private function generate(array $products = []): array
    {
        return $this->objects->create(Generator::class)->run($products);
    }

    private function product(string $fixture): Product
    {
        return $this->objects->create(ProductRepositoryInterface::class)->getById($this->id($fixture), false, null, true);
    }

    /**
     * @return string[][] Names of the fixtures, as Magento itself reads the links
     */
    private function links(string $fixture): array
    {
        $names = [];
        foreach (['jacket', 'better', 'cheaper', 'luxury', 'bottle'] as $name) {
            $names[$this->id($name)] = $name;
        }
        $product = $this->product($fixture);
        $read = static fn (array $ids) => array_map(static fn ($id) => $names[(int)$id], array_values($ids));
        return [
            'related' => $read($product->getRelatedProductIds()),
            'upsell' => $read($product->getUpSellProductIds()),
            'crosssell' => $read($product->getCrossSellProductIds()),
        ];
    }

    private function addByHand(string $fixture, string $linked, string $type): void
    {
        $product = $this->product($fixture);
        $link = $this->objects->create(\Magento\Catalog\Api\Data\ProductLinkInterface::class)
            ->setSku($product->getSku())->setLinkedProductSku($this->product($linked)->getSku())->setLinkType($type)->setPosition(1);
        $product->setProductLinks([...$product->getProductLinks(), $link]);
        $this->objects->create(ProductRepositoryInterface::class)->save($product);
    }

    private function generatedCount(): int
    {
        return (int)$this->db->value('SELECT count(*) FROM genaker_search_product_link');
    }

    public function testEachKindOfLinkIsChosenAndTheAiIsNotAsked(): void
    {
        $this->ai->requests = [];
        self::assertSame(['products' => 5, 'changed' => 4], $this->generate(), 'nothing fits the cheapest one');
        $links = $this->links('jacket');
        self::assertSame(['better'], $links['upsell'], 'a little more expensive, not ten times');
        self::assertSame(['bottle'], $links['crosssell'], 'of another category and cheaper');
        self::assertEqualsCanonicalizing(['cheaper', 'luxury'], $links['related']);
        self::assertSame([], $this->links('luxury')['upsell'], 'nothing is more expensive');
        self::assertSame([[], []], [$this->ai->requests, $this->ai->queries]);
    }

    public function testTheSecondRunChangesNothing(): void
    {
        $this->generate();
        $before = $this->db->rows('SELECT link_id FROM genaker_search_product_link ORDER BY 1');
        self::assertSame(['products' => 5, 'changed' => 0], $this->generate());
        self::assertSame($before, $this->db->rows('SELECT link_id FROM genaker_search_product_link ORDER BY 1'));
    }

    public function testLinksThatPeopleMadeStayAndCountInTheLimit(): void
    {
        $this->setting('links_related', '2');
        $this->addByHand('jacket', 'bottle', 'related');
        $this->generate();
        $related = $this->links('jacket')['related'];
        self::assertCount(2, $related);
        self::assertContains('bottle', $related);

        $command = new CommandTester($this->objects->create(LinksCommand::class));
        self::assertSame(Command::SUCCESS, $command->execute(['--clear' => true]));
        self::assertSame(['related' => ['bottle'], 'upsell' => [], 'crosssell' => []], $this->links('jacket'));
        self::assertSame(0, $this->generatedCount());
    }

    public function testRemovalLeavesOnlyWhatPeopleMade(): void
    {
        $this->addByHand('jacket', 'bottle', 'related');
        $this->generate();
        $config = $this->objects->get(WriterInterface::class);
        $config->save('catalog/search/vector_batch', '7');
        $config->save('catalog/search/engine', 'postgres');
        $this->objects->get(IndexerRegistry::class)->get(ProductLinks::ID)->setScheduled(true);
        $triggers = "SELECT count(*) FROM pg_trigger AS t JOIN pg_proc AS p ON p.oid = t.tgfoid"
            . " WHERE p.prosrc LIKE '%genaker_search%'";
        self::assertGreaterThan(0, $this->db->value($triggers));
        try {
            $command = new CommandTester($this->objects->create(RemoveCommand::class));
            $command->setInputs(['no']);
            self::assertSame(Command::FAILURE, $command->execute([]));
            self::assertGreaterThan(0, $this->generatedCount(), 'Nothing goes without a yes');

            self::assertSame(Command::SUCCESS, $command->execute(['--force' => true]));
            self::assertSame(['related' => ['bottle'], 'upsell' => [], 'crosssell' => []], $this->links('jacket'));
            self::assertSame(0, (int)$this->db->value($triggers));
            self::assertSame([], $this->db->rows("SELECT relname FROM pg_class WHERE relkind = 'r' AND relname LIKE 'pgsearch%'"));
            self::assertNull($this->db->value("SELECT to_regclass('genaker_search_product_links_cl')"));
            self::assertSame(
                [['catalog/search/engine', 'opensearch']],
                $this->db->rows("SELECT path, value FROM core_config_data WHERE path = 'catalog/search/engine'"
                    . " OR path LIKE 'catalog/search/postgres%' OR path LIKE 'catalog/search/vector%'")
            );
        } finally {
            $config->save('catalog/search/engine', 'postgres');
        }
    }

    public function testNewPriceGivesNewLinksForThatProductOnly(): void
    {
        $this->generate();
        $product = $this->product('better')->setPrice(300);
        $this->objects->create(ProductRepositoryInterface::class)->save($product);
        $this->objects->create(ProductLinks::class)->execute([$this->id('jacket')]);
        self::assertSame([], $this->links('jacket')['upsell']);
        self::assertContains('better', $this->links('jacket')['related']);
        self::assertContains('jacket', $this->links('cheaper')['upsell'], 'the other products are not touched');
    }

    public function testDeletedProductLeavesNoLinks(): void
    {
        $this->generate();
        $before = $this->generatedCount();
        $registry = $this->objects->get(Registry::class);
        $registry->unregister('isSecureArea');
        $registry->register('isSecureArea', true);
        $this->objects->create(ProductRepositoryInterface::class)->delete($this->product('bottle'));
        $registry->unregister('isSecureArea');
        self::assertLessThan($before, $this->generatedCount());
        self::assertSame(0, (int)$this->db->value(
            'SELECT count(*) FROM genaker_search_product_link g WHERE NOT EXISTS (SELECT 1 FROM catalog_product_link l WHERE l.link_id = g.link_id)'
        ));
        $this->reindex();
        self::assertSame(4, $this->generate()['products']);
    }

    public function testSwitchedOffNothingIsMade(): void
    {
        $this->setting('links_enabled', '0');
        $this->objects->create(ProductLinks::class)->executeFull();
        self::assertSame(0, $this->generatedCount());
        $command = new CommandTester($this->objects->create(LinksCommand::class));
        self::assertSame(Command::FAILURE, $command->execute([]));
        self::assertStringContainsString('links_enabled', $command->getDisplay());
    }
}
