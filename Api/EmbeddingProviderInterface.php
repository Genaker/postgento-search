<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Api;

/**
 * Turns texts into vectors with some AI service. To add a service, implement this and add the class to the "providers"
 * argument of Genaker\PgSearch\Model\Vector\ProviderPool in di.xml.
 */
interface EmbeddingProviderInterface
{
    /**
     * The name shown in the configuration
     */
    public function label(): string;

    /**
     * The model to use when the configuration names none
     */
    public function defaultModel(): string;

    /**
     * The least similarity, from 0 to 1, at which products are worth showing. Each service has its own scale.
     */
    public function defaultMinSimilarity(): float;

    /**
     * @param string[] $texts Descriptions of products
     * @return array<int, float[]> A vector for each text, in the same order
     */
    public function embedDocuments(array $texts, string $model, int $dimensions, string $apiKey): array;

    /**
     * @return float[] The vector of what a customer typed; it must be quick, because the customer is waiting
     */
    public function embedQuery(string $text, string $model, int $dimensions, string $apiKey): array;
}
