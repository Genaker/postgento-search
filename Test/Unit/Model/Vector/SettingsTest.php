<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Vector;

use Genaker\PgSearch\Api\EmbeddingProviderInterface;
use Genaker\PgSearch\Model\Vector\ProviderPool;
use Genaker\PgSearch\Model\Vector\Settings;
use Magento\Catalog\Model\Product\Link;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SettingsTest extends TestCase
{
    private function settings(array $values): Settings
    {
        $values += ['vector_provider' => 'ai', 'engine' => 'postgres'];
        $config = $this->createStub(ScopeConfigInterface::class);
        $value = static fn (string $path) => $values[str_replace('catalog/search/', '', $path)] ?? null;
        $config->method('getValue')->willReturnCallback($value);
        $config->method('isSetFlag')->willReturnCallback(static fn (string $path) => (bool)$value($path));
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('decrypt')->willReturn('secret');
        $ai = $this->createStub(EmbeddingProviderInterface::class);
        $ai->method('defaultModel')->willReturn('usual');
        $ai->method('defaultMinSimilarity')->willReturn(0.65);
        return new Settings($config, $encryptor, new ProviderPool(['ai' => $ai]));
    }

    #[DataProvider('numbers')]
    public function testNumbersStayInTheirLimits(string $method, string $name, ?string $value, int $expected): void
    {
        self::assertSame($expected, $this->settings(['vector_' . $name => $value])->$method());
    }

    public static function numbers(): array
    {
        return [
            ['batch', 'batch', '50', 50], ['batch', 'batch', '5000', 100], ['batch', 'batch', '0', 1], ['batch', 'batch', '', 1],
            ['textLength', 'text_length', '1000', 1000], ['textLength', 'text_length', '0', 0], ['textLength', 'text_length', '-5', 0],
            ['dimensions', 'dimensions', '768', 768], ['dimensions', 'dimensions', '9999', 4000], ['dimensions', 'dimensions', null, 1],
            ['perRun', 'per_run', '500', 500], ['perRun', 'per_run', '-1', 0],
        ];
    }

    public function testVectorsAreNeededForTheSearchOrForTheLinks(): void
    {
        self::assertFalse($this->settings([])->needsVectors());
        self::assertTrue($this->settings(['vector_enabled' => '1'])->needsVectors());
        $links = $this->settings(['links_enabled' => '1', 'links_related' => '8', 'links_upsell' => '-1']);
        self::assertTrue($links->needsVectors());
        self::assertFalse($links->isEnabled());
        self::assertSame(
            [Link::LINK_TYPE_RELATED => 8, Link::LINK_TYPE_UPSELL => 0, Link::LINK_TYPE_CROSSSELL => 0],
            $links->linkLimits()
        );
    }

    public function testVectorsDoNotDependOnTheSearchEngine(): void
    {
        $other = ['engine' => 'opensearch', 'vector_enabled' => '1'];
        self::assertFalse($this->settings($other)->isSearchEngine());
        self::assertFalse($this->settings($other)->isEnabled());
        self::assertFalse($this->settings($other)->needsVectors(), 'only our own search would use them');
        self::assertTrue($this->settings($other + ['links_enabled' => '1'])->needsVectors());
        self::assertTrue($this->settings($other + ['vector_products' => '1'])->needsVectors());
    }

    public function testKindOfIndex(): void
    {
        self::assertTrue($this->settings([])->isCompact());
        self::assertFalse($this->settings(['vector_index' => 'precise'])->isCompact());
    }

    public function testServiceGivesWhatIsNotConfigured(): void
    {
        self::assertSame(['usual', 0.65], [$this->settings([])->model(), $this->settings([])->minSimilarity()]);
        $own = $this->settings(['vector_model' => ' mine ', 'vector_min_similarity' => '0']);
        self::assertSame(['mine', 0.0], [$own->model(), $own->minSimilarity()]);
        $this->expectException(LocalizedException::class);
        $this->settings(['vector_provider' => 'unknown'])->model();
    }

    public function testKeyIsReadPlainOrEncrypted(): void
    {
        self::assertSame('secret', $this->settings(['vector_api_key' => '0:3:abc'])->apiKey());
        self::assertSame('plain-key', $this->settings(['vector_api_key' => 'plain-key'])->apiKey());
        self::assertSame('', $this->settings([])->apiKey());
    }

    /**
     * Vectors with other settings cannot be compared; a setting that does not change them must not lose paid ones
     */
    public function testOnlyTheModelAndTheSizeMakeNewVectors(): void
    {
        $space = $this->settings(['vector_dimensions' => '768'])->space();
        self::assertNotSame($space, $this->settings(['vector_dimensions' => '512'])->space());
        self::assertNotSame($space, $this->settings(['vector_dimensions' => '768', 'vector_model' => 'other'])->space());
        self::assertSame($space, $this->settings([
            'vector_dimensions' => '768', 'vector_index' => 'precise', 'vector_batch' => '7', 'vector_text_length' => '5',
        ])->space());
    }
}
