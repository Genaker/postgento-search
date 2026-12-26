<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Integration;

use Magento\TestFramework\TestCase\AbstractBackendController;

/**
 * The page Stores > Configuration > Catalog > Catalog as an administrator sees it
 *
 * @magentoAppArea adminhtml
 */
class AdminFormTest extends AbstractBackendController
{
    /** @var string */
    protected $uri = 'backend/admin/system_config/edit/section/catalog';

    /** @var string */
    protected $resource = 'Magento_Catalog::config_catalog';

    /** @var int Magento sends an administrator without this right to a section that they may see */
    protected $expectedNoAccessResponseCode = 302;

    /**
     * @magentoConfigFixture default/catalog/search/engine opensearch
     * @magentoConfigFixture default/catalog/search/vector_api_key secret-of-the-shop
     */
    public function testVectorsHaveTheirOwnGroupThatDoesNotDependOnTheSearchEngine(): void
    {
        $this->dispatch($this->uri);
        $page = $this->getResponse()->getBody();

        self::assertStringContainsString('Product Vectors (AI)', $page);
        self::assertStringContainsString('Catalog Search can stay on OpenSearch', $page);
        foreach (['vector_products', 'links_enabled', 'vector_provider', 'vector_api_key', 'vector_index'] as $field) {
            self::assertStringContainsString(sprintf('name="groups[genaker_vectors][fields][%s][value]"', $field), $page);
        }
        self::assertStringContainsString('name="groups[search][fields][vector_enabled][value]"', $page);
        self::assertStringContainsString('name="groups[search][fields][postgres_best_sellers][value]"', $page);
        self::assertStringContainsString('name="groups[search][fields][postgres_typos][value]"', $page);
        self::assertStringNotContainsString('secret-of-the-shop', $page, 'The key is never shown');
    }

    public function testPostgresIsOneOfTheSearchEngines(): void
    {
        $this->dispatch($this->uri);
        $page = $this->getResponse()->getBody();

        self::assertSame(1, preg_match('/<select[^>]+name="groups\[search\]\[fields\]\[engine\]\[value\]".*?<\/select>/s', $page, $engine));
        self::assertStringContainsString('value="postgres"', $engine[0]);
        self::assertStringContainsString('value="opensearch"', $engine[0]);
    }

    public function testRankingIsChosenAmongWhatTheModuleKnows(): void
    {
        $this->dispatch($this->uri);
        $page = $this->getResponse()->getBody();

        $select = '/<select[^>]+name="groups\[search\]\[fields\]\[postgres_ranking\]\[value\]".*?<\/select>/s';
        self::assertSame(1, preg_match($select, $page, $ranking));
        self::assertSame(1, preg_match('/value="auto"[^>]*selected/', $ranking[0]), 'Automatic is the default');
        foreach (['paradedb', 'textsearch', 'builtin'] as $value) {
            self::assertStringContainsString(sprintf('value="%s"', $value), $ranking[0]);
        }
    }
}
