<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Integration\Stub;

use Genaker\PgSearch\Api\EmbeddingProviderInterface;

/**
 * An AI service that costs nothing: it "understands" three subjects by their words and remembers what it was asked
 */
class FakeAi implements EmbeddingProviderInterface
{
    public const DIMENSIONS = 8;
    private const SUBJECTS = [
        ['jacket', 'fleece', 'warm', 'cold', 'outside', 'hoodie'],
        ['bottle', 'water', 'thirst', 'drink'],
        ['backpack', 'laptop', 'carry', 'bag'],
    ];

    /** @var string[][] Texts of products, one list for each request */
    public array $requests = [];
    /** @var string[] */
    public array $queries = [];
    public bool $isDown = false;

    public function label(): string
    {
        return 'Fake';
    }

    public function defaultModel(): string
    {
        return 'fake-1';
    }

    public function defaultMinSimilarity(): float
    {
        return 0.5;
    }

    public function embedDocuments(array $texts, string $model, int $dimensions, string $apiKey): array
    {
        $this->requests[] = $texts;
        return array_map($this->vector(...), $texts);
    }

    public function embedQuery(string $text, string $model, int $dimensions, string $apiKey): array
    {
        $this->queries[] = $text;
        return $this->vector($text);
    }

    private function vector(string $text): array
    {
        if ($this->isDown) {
            throw new \RuntimeException('The service is down.');
        }
        $vector = array_fill(0, self::DIMENSIONS, -0.05);
        foreach (self::SUBJECTS as $place => $words) {
            foreach ($words as $word) {
                $vector[$place] += substr_count(mb_strtolower($text), $word);
            }
        }
        return $vector;
    }
}
