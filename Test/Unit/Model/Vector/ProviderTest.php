<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Vector;

use Genaker\PgSearch\Model\Vector\JsonClient;
use Genaker\PgSearch\Model\Vector\Provider\Gemini;
use Genaker\PgSearch\Model\Vector\Provider\OpenAi;
use PHPUnit\Framework\TestCase;

class ProviderTest extends TestCase
{
    private array $sent = [];

    private function client(array $answer): JsonClient
    {
        $client = $this->createStub(JsonClient::class);
        $client->method('post')->willReturnCallback(function (string $url, array $headers, array $body) use ($answer) {
            $this->sent = [$url, $headers, $body];
            return $answer;
        });
        return $client;
    }

    public function testGeminiGetsThePurposeInTheText(): void
    {
        $gemini = new Gemini($this->client(['embeddings' => [['values' => [1.0]], ['values' => [2.0]]]]));
        self::assertSame([[1.0], [2.0]], $gemini->embedDocuments(['a', 'b'], 'gemini-embedding-2', 768, 'k'));
        self::assertSame(['x-goog-api-key' => 'k'], $this->sent[1]);
        self::assertSame('title: none | text: a', $this->sent[2]['requests'][0]['content']['parts'][0]['text']);
        self::assertSame(768, $this->sent[2]['requests'][0]['outputDimensionality']);
    }

    public function testFirstGeminiModelGetsThePurposeAsAField(): void
    {
        $gemini = new Gemini($this->client(['embeddings' => [['values' => [1.0]]]]));
        self::assertSame([1.0], $gemini->embedQuery('bag', 'gemini-embedding-001', 768, 'k'));
        self::assertSame('RETRIEVAL_QUERY', $this->sent[2]['requests'][0]['taskType']);
        self::assertSame('bag', $this->sent[2]['requests'][0]['content']['parts'][0]['text']);
    }

    public function testOpenAiVectorsKeepTheOrderOfTheTexts(): void
    {
        $answer = ['data' => [['index' => 1, 'embedding' => [2.0]], ['index' => 0, 'embedding' => [1.0]]]];
        $openAi = new OpenAi($this->client($answer));
        self::assertSame([[1.0], [2.0]], $openAi->embedDocuments(['a', 'b'], 'text-embedding-3-small', 768, 'k'));
    }
}
