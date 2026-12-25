<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Vector\Provider;

use Genaker\PgSearch\Api\EmbeddingProviderInterface;
use Genaker\PgSearch\Model\Vector\JsonClient;

class Gemini implements EmbeddingProviderInterface
{
    private const URL = 'https://generativelanguage.googleapis.com/v1beta/models/%s:batchEmbedContents';
    private const FIRST_GENERATION = 'gemini-embedding-001';

    public function __construct(private readonly JsonClient $client)
    {
    }

    public function label(): string
    {
        return 'Google Gemini';
    }

    public function defaultModel(): string
    {
        return 'gemini-embedding-2';
    }

    public function defaultMinSimilarity(): float
    {
        return 0.65;
    }

    public function embedDocuments(array $texts, string $model, int $dimensions, string $apiKey): array
    {
        return $this->embed($texts, false, $model, $dimensions, $apiKey, 60);
    }

    public function embedQuery(string $text, string $model, int $dimensions, string $apiKey): array
    {
        return $this->embed([$text], true, $model, $dimensions, $apiKey, 3)[0] ?? [];
    }

    private function embed(
        array $texts,
        bool $isQuery,
        string $model,
        int $dimensions,
        string $apiKey,
        int $timeout
    ): array {
        $requests = [];
        foreach ($texts as $text) {
            $request = ['model' => 'models/' . $model, 'outputDimensionality' => $dimensions];
            // The first model takes the purpose of the text as a field, later ones read it from the text itself
            if ($model === self::FIRST_GENERATION) {
                $request['taskType'] = $isQuery ? 'RETRIEVAL_QUERY' : 'RETRIEVAL_DOCUMENT';
            } else {
                $text = ($isQuery ? 'task: search result | query: ' : 'title: none | text: ') . $text;
            }
            $request['content'] = ['parts' => [['text' => $text]]];
            $requests[] = $request;
        }
        $answer = $this->client->post(
            sprintf(self::URL, rawurlencode($model)),
            ['x-goog-api-key' => $apiKey],
            ['requests' => $requests],
            $timeout
        );
        return array_column($answer['embeddings'] ?? [], 'values');
    }
}
