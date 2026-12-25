<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Api;

/**
 * Products by meaning, for other modules: recommendations, a chat, RAG. It works with any search engine, as long as
 * vectors of products are switched on. Every product it returns can be seen in the store.
 */
interface SimilarProductsInterface
{
    /**
     * Products about what the text says. The text goes to the AI service, unless the same one was asked for before.
     *
     * @param string $text For example a question of a customer
     * @param int $storeId
     * @param int $limit
     * @return array<int, float> Product id => similarity from 0 to 1, the closest first
     */
    public function toText(string $text, int $storeId, int $limit = 10): array;

    /**
     * Products like this one. The AI service is not asked: the product already has its vector.
     *
     * @param int $productId
     * @param int $storeId
     * @param int $limit
     * @return array<int, float> Product id => similarity from 0 to 1, the closest first; without the product itself
     */
    public function toProduct(int $productId, int $storeId, int $limit = 10): array;
}
