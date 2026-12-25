<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Vector\Provider;

use Genaker\PgSearch\Api\EmbeddingProviderInterface;
use Genaker\PgSearch\Model\Vector\JsonClient;

class OpenAi implements EmbeddingProviderInterface
{
    private const URL = 'https://api.openai.com/v1/embeddings';

    public function __construct(private readonly JsonClient $client)
    {
    }

    public function label(): string
    {
        return 'OpenAI';
    }

    public function defaultModel(): string
    {
        return 'text-embedding-3-small';
    }

    public function defaultMinSimilarity(): float
    {
        return 0.35;
    }

    public function embedDocuments(array $texts, string $model, int $dimensions, string $apiKey): array
    {
        return $this->embed($texts, $model, $dimensions, $apiKey, 60);
    }

    public function embedQuery(string $text, string $model, int $dimensions, string $apiKey): array
    {
        return $this->embed([$text], $model, $dimensions, $apiKey, 3)[0] ?? [];
    }

    private function embed(array $texts, string $model, int $dimensions, string $apiKey, int $timeout): array
    {
        $answer = $this->client->post(
            self::URL,
            ['Authorization' => 'Bearer ' . $apiKey],
            ['input' => array_values($texts), 'model' => $model, 'dimensions' => $dimensions],
            $timeout
        );
        $vectors = array_column($answer['data'] ?? [], 'embedding', 'index');
        ksort($vectors);
        return array_values($vectors);
    }
}
