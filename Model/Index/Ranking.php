<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Index;

use Genaker\PgSearch\Model\Db;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;

/**
 * What ranks the results of a search by words. The setting catalog/search/postgres_ranking chooses it:
 *
 * - "auto", the default: the best that the search database has. ParadeDB (the pg_search extension, 0.25.0 or later)
 *   when search has a database of its own without replicas and the extension is there, otherwise BM25 of the
 *   pg_textsearch extension when that is there, otherwise the full-text search that is built into Postgres.
 *   ParadeDB Community does not copy its index to physical replicas, so with "search_read" connections ParadeDB is
 *   used only when the setting names it.
 * - "paradedb", "textsearch": that one, and an error when the search database is not ready for it.
 * - "builtin": the full-text search that is built into Postgres, whatever is installed.
 *
 * The database is asked only when an index is created, which is at installation and at a full reindex. The answer
 * is kept with the index, and a search reads it from there: a search never asks what is installed.
 */
class Ranking
{
    public const PATH = 'catalog/search/postgres_ranking';
    public const AUTO = 'auto';
    public const BUILT_IN = 'builtin';
    public const TEXTSEARCH = 'textsearch';

    private const TEXTSEARCH_EXTENSION = 'pg_textsearch';
    private const REPEAT = 3;

    private ?string $engine = null;

    public function __construct(
        private readonly Db $db,
        private readonly ScopeConfigInterface $config,
        private readonly ParadeDb $paradeDb
    ) {
    }

    /**
     * Asks the search database, so it is for the creation of an index only
     *
     * @return string ParadeDb::NAME, self::TEXTSEARCH, or an empty string for the search built into Postgres
     * @throws LocalizedException When the setting names an extension and the search database is not ready for it
     */
    public function engine(): string
    {
        return $this->engine ??= match ((string)$this->config->getValue(self::PATH)) {
            self::BUILT_IN => '',
            ParadeDb::NAME => $this->paradeDb(),
            self::TEXTSEARCH => $this->textsearch(),
            default => $this->best(),
        };
    }

    private function best(): string
    {
        if ($this->db->isSeparate() && !$this->db->hasReplicas() && $this->isNewEnough($this->paradeDbVersion())) {
            return ParadeDb::NAME;
        }
        return $this->has(self::TEXTSEARCH_EXTENSION) ? self::TEXTSEARCH : '';
    }

    private function paradeDb(): string
    {
        if (!$this->db->isSeparate()) {
            throw new LocalizedException(__(
                'Ranking by ParadeDB needs a search database of its own: add the connection "search" to'
                . ' app/etc/env.php, or choose another ranking.'
            ));
        }
        $version = $this->paradeDbVersion();
        if ($version === '') {
            throw new LocalizedException(__(
                'The search database has no ParadeDB: run CREATE EXTENSION pg_search in it, or choose another ranking.'
            ));
        }
        if (!$this->isNewEnough($version)) {
            throw new LocalizedException(__(
                'ParadeDB (pg_search) %1 in the search database is too old: version %2 or later is needed.'
                . ' Update it, or choose another ranking.',
                $version,
                ParadeDb::MINIMUM
            ));
        }
        return ParadeDb::NAME;
    }

    /**
     * @return string Version of pg_search in the search database, empty when it is not installed
     */
    private function paradeDbVersion(): string
    {
        return (string)$this->db->value('SELECT extversion FROM pg_extension WHERE extname = ?', [ParadeDb::EXTENSION]);
    }

    private function isNewEnough(string $version): bool
    {
        return $version !== '' && version_compare($version, ParadeDb::MINIMUM, '>=');
    }

    private function textsearch(): string
    {
        if (!$this->has(self::TEXTSEARCH_EXTENSION)) {
            throw new LocalizedException(__(
                'The search database has no pg_textsearch: run CREATE EXTENSION pg_textsearch in it, or choose'
                . ' another ranking.'
            ));
        }
        return self::TEXTSEARCH;
    }

    private function has(string $extension): bool
    {
        return (bool)$this->db->value('SELECT 1 FROM pg_extension WHERE extname = ?', [$extension]);
    }

    /**
     * @param string $engine What engine() returned when the index was created
     * @param bool $hasHidden Whether the table has products that customers must not find
     */
    public function createIndex(string $name, string $table, string $config, string $engine = self::TEXTSEARCH, bool $hasHidden = false): void
    {
        if ($engine === ParadeDb::NAME) {
            $version = (string)$this->db->value('SELECT extversion FROM pg_extension WHERE extname = ?', [ParadeDb::EXTENSION]);
            $this->db->run($this->paradeDb->indexSql($name, $table, $config, $version) . ($hasHidden ? ' WHERE NOT hidden' : ''));
            return;
        }
        $this->db->run(sprintf(
            'CREATE INDEX IF NOT EXISTS "%s" ON "%s" USING bm25 (body) WITH (text_config = \'%s\')%s',
            $name,
            $table,
            $config,
            $hasHidden ? ' WHERE NOT hidden' : ''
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
