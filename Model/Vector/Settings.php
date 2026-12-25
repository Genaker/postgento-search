<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Vector;

use Magento\Catalog\Model\Product\Link;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;

class Settings
{
    private const ENGINE_PATH = 'catalog/search/engine';
    private const ENGINE = 'postgres';
    private const PATH = 'catalog/search/vector_';
    private const LINKS_PATH = 'catalog/search/links_';
    /** An index over half-precision vectors cannot have more */
    private const MAX_DIMENSIONS = 4000;
    /** Gemini takes no more texts in one request */
    private const MAX_BATCH = 100;

    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly EncryptorInterface $encryptor,
        private readonly ProviderPool $providers
    ) {
    }

    /**
     * Whether the shop searches with this module. Vectors do not depend on it, see needsVectors()
     */
    public function isSearchEngine(): bool
    {
        return $this->config->getValue(self::ENGINE_PATH) === self::ENGINE;
    }

    /**
     * Whether the search looks for products by meaning
     */
    public function isEnabled(): bool
    {
        return $this->isSearchEngine() && $this->config->isSetFlag(self::PATH . 'enabled');
    }

    /**
     * Whether products need vectors at all: for the search, for generated product links or for other modules
     */
    public function needsVectors(): bool
    {
        return $this->isEnabled() || $this->isLinksEnabled() || $this->config->isSetFlag(self::PATH . 'products');
    }

    public function isLinksEnabled(): bool
    {
        return $this->config->isSetFlag(self::LINKS_PATH . 'enabled');
    }

    /**
     * @return array<int, int> Link type => how many products
     */
    public function linkLimits(): array
    {
        $limits = [];
        foreach ([
            Link::LINK_TYPE_RELATED => 'related',
            Link::LINK_TYPE_UPSELL => 'upsell',
            Link::LINK_TYPE_CROSSSELL => 'crosssell',
        ] as $type => $name) {
            $limits[$type] = max(0, (int)$this->config->getValue(self::LINKS_PATH . $name));
        }
        return $limits;
    }

    public function provider(): string
    {
        return $this->value('provider');
    }

    public function model(): string
    {
        return $this->value('model') ?: $this->providers->get($this->provider())->defaultModel();
    }

    public function dimensions(): int
    {
        return min(self::MAX_DIMENSIONS, max(1, (int)$this->value('dimensions')));
    }

    /**
     * Whether the index keeps one bit for each number of a vector
     */
    public function isCompact(): bool
    {
        return $this->value('index') !== IndexType::PRECISE;
    }

    /**
     * @return int How many characters of a product are sent, 0 for all of them
     */
    public function textLength(): int
    {
        return max(0, (int)$this->value('text_length'));
    }

    /**
     * @return int How many products are sent in one request
     */
    public function batch(): int
    {
        return min(self::MAX_BATCH, max(1, (int)$this->value('batch')));
    }

    public function minSimilarity(): float
    {
        $value = $this->value('min_similarity');
        return $value === '' ? $this->providers->get($this->provider())->defaultMinSimilarity() : (float)$value;
    }

    public function perRun(): int
    {
        return max(0, (int)$this->value('per_run'));
    }

    /**
     * The admin panel saves the key encrypted; a key from an environment variable or env.php may be plain
     */
    public function apiKey(): string
    {
        $key = $this->value('api_key');
        return preg_match('/^\d+:\d+:/', $key) === 1 ? (string)$this->encryptor->decrypt($key) : $key;
    }

    /**
     * Vectors of different models cannot be compared, so each combination has a table of its own
     */
    public function space(): string
    {
        return substr(hash('sha256', $this->provider() . '|' . $this->model() . '|' . $this->dimensions()), 0, 12);
    }

    private function value(string $name): string
    {
        return trim((string)$this->config->getValue(self::PATH . $name));
    }
}
