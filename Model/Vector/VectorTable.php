<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Vector;

use Genaker\PgSearch\Model\Db;
use Magento\Framework\Exception\LocalizedException;

/**
 * Vectors by the hash of the text they were made from. A full reindex makes new search tables but the same texts, so
 * nothing is sent to the AI service, and paid for, twice.
 *
 * The compact index has only the sign of each number, one bit instead of 16. It finds a few times more vectors than
 * needed, and their full numbers from the table then put them in order.
 */
class VectorTable
{
    private const PREFIX = 'pgsearch_vector_';
    private const COMPACT_CANDIDATES = 4;
    /** The most that pgvector allows */
    private const MAX_SCAN = 1000;

    /** @var array<string, bool> */
    private array $found = [];
    private int $prepared = 0;

    public function __construct(private readonly Db $db, private readonly Settings $settings)
    {
    }

    public function exists(string $space): bool
    {
        // Only "yes" is remembered: another process can make the table while this one works
        if (!isset($this->found[$space])
            && $this->db->value('SELECT to_regclass(?)', ['"' . $this->name($space) . '"']) !== null
        ) {
            $this->found[$space] = true;
        }
        return isset($this->found[$space]);
    }

    /**
     * Makes the table and its index. When another kind of index was chosen, the vectors stay and only the index is new
     */
    public function create(string $space): void
    {
        if (!$this->exists($space)) {
            $this->createTable($space);
        }
        $name = $this->name($space);
        $dimensions = $this->settings->dimensions();
        [$index, $other, $column] = $this->settings->isCompact()
            ? ['ib', 'ih', "(binary_quantize(embedding)::bit($dimensions)) bit_hamming_ops"]
            : ['ih', 'ib', 'embedding halfvec_cosine_ops'];
        if ($this->db->value('SELECT to_regclass(?)', ['"' . $name . '_' . $index . '"']) === null) {
            $this->db->run(sprintf('CREATE INDEX "%1$s_%2$s" ON "%1$s" USING hnsw (%3$s)', $name, $index, $column));
        }
        $this->db->run(sprintf('DROP INDEX IF EXISTS "%s_%s"', $name, $other));
    }

    private function createTable(string $space): void
    {
        if (!$this->db->value("SELECT 1 FROM pg_extension WHERE extname = 'vector'")) {
            throw new LocalizedException(__('Vector search needs "CREATE EXTENSION vector" (pgvector) in the search database.'));
        }
        $this->db->run(sprintf(
            'CREATE TABLE IF NOT EXISTS "%s" (hash uuid PRIMARY KEY, embedding halfvec(%d) NOT NULL)',
            $this->name($space),
            $this->settings->dimensions()
        ));
        $this->found[$space] = true;
    }

    /**
     * Products a customer can find that have no vector yet, one for each different text
     *
     * @param array{table: string, text: string} $index
     * @param int[] $visible Numbers of the filter values "visible in search"
     * @param int[] $products Only these products, or all when empty
     * @return array<string, string> Hash => text
     */
    public function missing(array $index, string $space, array $visible, array $products, int $limit): array
    {
        $rows = $this->db->rows(
            sprintf(
                'SELECT x.vhash, min(x.vtext) FROM "%s" AS x JOIN "%s" AS h ON h.id = x.id'
                . ' WHERE x.vhash IS NOT NULL AND h.facets && ?::int[]%s'
                . ' AND NOT EXISTS (SELECT 1 FROM "%s" AS v WHERE v.hash = x.vhash)'
                . ' GROUP BY x.vhash ORDER BY min(x.id) LIMIT %d',
                $index['text'],
                $index['table'],
                $products ? ' AND x.id = ANY(?::bigint[])' : '',
                $this->name($space),
                $limit
            ),
            [$this->db->arrayLiteral($visible), ...($products ? [$this->db->arrayLiteral($products)] : [])]
        );
        return array_column($rows, 1, 0);
    }

    /**
     * @param array<string, float[]> $vectors Hash => vector
     */
    public function save(string $space, array $vectors): void
    {
        $this->db->run(
            sprintf(
                'INSERT INTO "%s" (hash, embedding) SELECT h::uuid, e::halfvec FROM unnest(?::text[], ?::text[]) AS n(h, e)'
                . ' ON CONFLICT (hash) DO NOTHING',
                $this->name($space)
            ),
            [
                $this->db->arrayLiteral(array_keys($vectors)),
                $this->db->arrayLiteral(array_map($this->literal(...), $vectors)),
            ]
        );
    }

    /**
     * Deletes vectors that belong to no product of these search indexes
     *
     * @param non-empty-array<array{text: string}> $indexes
     */
    public function removeUnused(string $space, array $indexes): int
    {
        $used = array_map(
            static fn (array $index) => sprintf('SELECT vhash FROM "%s" WHERE vhash IS NOT NULL', $index['text']),
            $indexes
        );
        return $this->db->run(sprintf(
            'DELETE FROM "%s" AS v WHERE NOT EXISTS (SELECT 1 FROM (%s) AS u WHERE u.vhash = v.hash)',
            $this->name($space),
            implode(' UNION ALL ', $used)
        ))->rowCount();
    }

    /**
     * By default pgvector finds 40 vectors at most, however many are asked for
     */
    public function prepareScan(int $neighbours): void
    {
        $candidates = min(self::MAX_SCAN, $this->candidates($neighbours));
        if ($this->prepared < $candidates) {
            $this->db->run("SELECT set_config('hnsw.ef_search', ?, false)", [(string)$candidates]);
            $this->prepared = $candidates;
        }
    }

    /**
     * @param string $vector SQL expression of the vector to compare with
     * @return string Query for the hash and distance of the closest vectors, the closest first
     */
    public function neighbours(string $space, string $vector, int $limit): string
    {
        $from = sprintf('SELECT v.hash, v.embedding <=> %s AS distance FROM ', $vector);
        if (!$this->settings->isCompact()) {
            return sprintf('%s"%s" AS v ORDER BY v.embedding <=> %s LIMIT %d', $from, $this->name($space), $vector, $limit);
        }
        return sprintf(
            '%1$s(SELECT c.hash, c.embedding FROM "%2$s" AS c ORDER BY binary_quantize(c.embedding)::bit(%3$d)'
            . ' <~> binary_quantize(%4$s)::bit(%3$d) LIMIT %5$d) AS v ORDER BY distance LIMIT %6$d',
            $from,
            $this->name($space),
            $this->settings->dimensions(),
            $vector,
            $this->candidates($limit),
            $limit
        );
    }

    private function candidates(int $neighbours): int
    {
        return $this->settings->isCompact() ? $neighbours * self::COMPACT_CANDIDATES : $neighbours;
    }

    /**
     * @param array{text: string} $index
     * @param float[] $vector
     * @return array<int, float> Product => similarity from 0 to 1, the closest first
     */
    public function nearest(array $index, string $space, array $vector, float $minSimilarity, int $limit): array
    {
        $this->prepareScan($limit);
        $rows = $this->db->rows(
            sprintf(
                'WITH q AS MATERIALIZED (SELECT ?::halfvec(%1$d) AS v), near AS MATERIALIZED (%4$s)'
                . ' SELECT x.id, 1 - near.distance FROM near JOIN "%3$s" AS x ON x.vhash = near.hash WHERE near.distance <= ?'
                . ' ORDER BY near.distance, x.id LIMIT %2$d',
                $this->settings->dimensions(),
                $limit,
                $index['text'],
                $this->neighbours($space, '(SELECT v FROM q)', $limit)
            ),
            [$this->literal($vector), 1 - $minSimilarity]
        );
        return array_map('floatval', array_column($rows, 1, 0));
    }

    /**
     * @param array{text: string} $index
     * @return float[]|null
     */
    public function ofProduct(array $index, string $space, int $productId): ?array
    {
        $vector = $this->db->value(
            sprintf(
                'SELECT v.embedding::text FROM "%s" AS x JOIN "%s" AS v ON v.hash = x.vhash WHERE x.id = ?',
                $index['text'],
                $this->name($space)
            ),
            [$productId]
        );
        return is_string($vector) ? json_decode($vector, true) : null;
    }

    public function name(string $space): string
    {
        return $this->db->tableName(self::PREFIX . $space);
    }

    private function literal(array $vector): string
    {
        return '[' . implode(',', array_map('floatval', $vector)) . ']';
    }
}
