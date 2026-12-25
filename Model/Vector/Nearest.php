<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Vector;

use Magento\Framework\App\CacheInterface;
use Psr\Log\LoggerInterface;

/**
 * Finds products by the meaning of what a customer typed. Whatever goes wrong here, the search by words still answers.
 */
class Nearest
{
    private const LIMIT = 100;
    private const CACHE_DAYS = 30;

    /** @var array<string, int[]> */
    private array $memo = [];

    public function __construct(
        private readonly Settings $settings,
        private readonly ProviderPool $providers,
        private readonly VectorTable $table,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param array{table: string, text: string, meta: array} $index
     * @return int[] Product ids, the closest first; empty when vector search is off or has nothing to add
     */
    public function find(array $index, string $text): array
    {
        $text = $this->normalize($text);
        if ($text === '' || empty($index['meta']['vector']) || $this->isCode($text) || !$this->settings->isEnabled()) {
            return [];
        }
        return $this->memo[$index['table'] . '|' . $text] ??= $this->ask($index, $text);
    }

    /**
     * The same question in other letters or with other spaces needs no vector of its own
     */
    public function normalize(string $text): string
    {
        return mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $text)));
    }

    public function forget(): void
    {
        $this->memo = [];
    }

    private function ask(array $index, string $text): array
    {
        try {
            $space = $this->settings->space();
            if (!$this->table->exists($space)) {
                return [];
            }
            return array_keys($this->table->nearest(
                $index,
                $space,
                $this->vector($space, $text),
                $this->settings->minSimilarity(),
                self::LIMIT
            ));
        } catch (\Exception $e) {
            $this->logger->error('Vector search is skipped: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Customers type the same things, so the vector of a text is asked for once
     *
     * @param string $text As normalize() returns it
     */
    public function vector(string $space, string $text): array
    {
        $key = 'genaker_search_vector_' . $space . hash('sha256', $text);
        $saved = $this->cache->load($key);
        if ($saved) {
            return json_decode((string)$saved, true);
        }
        $vector = $this->providers->get($this->settings->provider())->embedQuery(
            $text,
            $this->settings->model(),
            $this->settings->dimensions(),
            $this->settings->apiKey()
        );
        $this->cache->save((string)json_encode($vector), $key, [], self::CACHE_DAYS * 86400);
        return $vector;
    }

    /**
     * One word with a digit is an article number: it has no meaning to compare, only an exact match
     */
    public function isCode(string $text): bool
    {
        return !str_contains($text, ' ') && preg_match('/\d/', $text) === 1;
    }
}
