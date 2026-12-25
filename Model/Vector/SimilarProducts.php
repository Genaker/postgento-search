<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Vector;

use Genaker\PgSearch\Api\SimilarProductsInterface;
use Genaker\PgSearch\Model\Index\Store;

class SimilarProducts implements SimilarProductsInterface
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Store $store,
        private readonly VectorTable $table,
        private readonly Nearest $nearest
    ) {
    }

    /**
     * @inheritDoc
     */
    public function toText(string $text, int $storeId, int $limit = 10): array
    {
        $text = $this->nearest->normalize($text);
        $index = $text === '' ? null : $this->index($storeId);
        return $index === null ? [] : $this->closest($index, $this->nearest->vector($this->settings->space(), $text), $limit);
    }

    /**
     * @inheritDoc
     */
    public function toProduct(int $productId, int $storeId, int $limit = 10): array
    {
        $index = $this->index($storeId);
        $vector = $index === null ? null : $this->table->ofProduct($index, $this->settings->space(), $productId);
        if ($vector === null) {
            return [];
        }
        $found = $this->closest($index, $vector, $limit + 1);
        unset($found[$productId]);
        return array_slice($found, 0, $limit, true);
    }

    private function closest(array $index, array $vector, int $limit): array
    {
        return $this->table->nearest($index, $this->settings->space(), $vector, $this->settings->minSimilarity(), max(1, $limit));
    }

    /**
     * @return array|null The index of the store, when it has vectors
     */
    private function index(int $storeId): ?array
    {
        if (!$this->settings->needsVectors() || !$this->table->exists($this->settings->space())) {
            return null;
        }
        $index = $this->store->liveIndexes()[$storeId] ?? null;
        return empty($index['meta']['vector']) ? null : $index;
    }
}
