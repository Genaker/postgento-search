<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Index;

use Genaker\PgSearch\Model\Db;
use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * BM25 ranking by the pg_textsearch extension. Without the extension, or when it is switched off in the configuration,
 * results are ranked by the full-text search that is built into Postgres.
 */
class Ranking
{
    private const PATH = 'catalog/search/postgres_ranking';
    private const BUILT_IN = 'builtin';
    private const REPEAT = 3;

    private ?bool $available = null;

    public function __construct(private readonly Db $db, private readonly ScopeConfigInterface $config)
    {
    }

    public function isAvailable(): bool
    {
        return $this->available ??= $this->config->getValue(self::PATH) !== self::BUILT_IN
            && (bool)$this->db->value("SELECT 1 FROM pg_extension WHERE extname = 'pg_textsearch'");
    }

    public function createIndex(string $name, string $table, string $config): void
    {
        $this->db->run(sprintf(
            'CREATE INDEX IF NOT EXISTS "%s" ON "%s" USING bm25 (body) WITH (text_config = \'%s\')',
            $name,
            $table,
            $config
        ));
    }

    /**
     * BM25 reads one text, so a more important field is repeated in it according to its search weight
     *
     * @param array $row Texts of the document by weight class, under a, b, c and d
     * @param array<string, float> $weights Weight class => weight, the greatest is 1
     */
    public function body(array $row, array $weights): string
    {
        $parts = [];
        foreach (['a' => 'A', 'b' => 'B', 'c' => 'C', 'd' => 'D'] as $key => $class) {
            $text = trim((string)($row[$key] ?? ''));
            if ($text !== '') {
                array_push($parts, ...array_fill(0, max(1, (int)round(self::REPEAT * ($weights[$class] ?? 0))), $text));
            }
        }
        return implode(' ', $parts);
    }
}
