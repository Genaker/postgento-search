<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Links;

use Genaker\PgSearch\Model\Db;
use Genaker\PgSearch\Model\Index\Store;
use Genaker\PgSearch\Model\Query\Columns;
use Genaker\PgSearch\Model\Vector\Settings;
use Genaker\PgSearch\Model\Vector\VectorTable;

/**
 * Finds the products closest in meaning to each product, inside its own categories and outside them. Everything is
 * already in the search database, so the AI service is not asked.
 */
class Candidates
{
    private const NEIGHBOURS = 200;
    private const SAMPLE = 2000;

    public function __construct(
        private readonly Db $db,
        private readonly Store $store,
        private readonly VectorTable $vectors,
        private readonly Settings $settings
    ) {
    }

    /**
     * Search indexes, one for a store, that have vectors to compare
     *
     * @return array[]
     */
    public function indexes(): array
    {
        if (!$this->vectors->exists($this->settings->space())) {
            return [];
        }
        return array_values(array_filter(
            $this->store->liveIndexes(),
            static fn (array $index) => !empty($index['meta']['vector'])
        ));
    }

    /**
     * @param int[] $only Only these products, or all when empty
     * @return int[] The next products that have a vector and can be found in the store
     */
    public function next(array $index, int $after, int $limit, array $only = []): array
    {
        $rows = $this->db->rows(
            sprintf(
                'SELECT x.id FROM "%s" AS x JOIN "%s" AS h ON h.id = x.id JOIN "%s" AS v ON v.hash = x.vhash'
                . ' WHERE x.id > ? AND h.facets && ?::int[]%s ORDER BY x.id LIMIT %d',
                $index['text'],
                $index['table'],
                $this->vectors->name($this->settings->space()),
                $only ? ' AND x.id = ANY(?::bigint[])' : '',
                $limit
            ),
            [$after, $this->visible($index), ...($only ? [$this->db->arrayLiteral($only)] : [])]
        );
        return array_map('intval', array_column($rows, 0));
    }

    /**
     * @param int[] $ids
     * @param array<int, int> $levels Category id => how deep it is in the tree
     * @return array<int, array{price: float|null, same: array, other: array}> Lists of [product id, price], the closest
     * first
     */
    public function find(array $index, array $ids, array $levels): array
    {
        $price = $this->price($index);
        $found = [];
        $rows = $this->db->rows(
            sprintf(
                'SELECT h.id, %s, h.facets FROM "%s" AS h WHERE h.id = ANY(?::bigint[])',
                $price,
                $index['table']
            ),
            [$this->db->arrayLiteral($ids)]
        );
        $categories = array_flip($this->store->dictionary($index['table'])['category_ids'] ?? []);
        $own = [];
        foreach ($rows as [$id, $value, $facets]) {
            $found[(int)$id] = ['price' => $value === null ? null : (float)$value, 'same' => [], 'other' => []];
            $own[(int)$id] = '{' . implode(',', $this->deepest(explode(',', trim((string)$facets, '{}')), $categories, $levels)) . '}';
        }
        if (!$own) {
            return [];
        }
        $this->vectors->prepareScan(self::NEIGHBOURS);
        $this->add($found, $index, $price, $own, false);
        $lonely = array_filter($own, static fn (int $id) => !$found[$id]['other'], ARRAY_FILTER_USE_KEY);
        if ($lonely) {
            $this->add($found, $index, $price, $lonely, true);
        }
        return $found;
    }

    /**
     * Walks over the index of vectors from each product to its neighbours and only then looks at their categories: a
     * filter inside the walk makes Postgres compare every product with every other one.
     *
     * In a category with thousands of alike products all neighbours are from it. For such products the ones of another
     * kind are taken from a sample of the catalog. The first hashes are as good as random ones and are the same in
     * every run, so links do not change without a reason.
     *
     * @param array<int, string> $own Product => numbers of its categories, as a Postgres array
     */
    private function add(array &$found, array $index, string $price, array $own, bool $fromSample): void
    {
        $space = $this->settings->space();
        $vectors = $this->vectors->name($space);
        $near = $fromSample
            ? 'SELECT v.hash, v.embedding <=> pv.embedding AS distance FROM sample AS v ORDER BY distance LIMIT '
                . self::NEIGHBOURS
            : $this->vectors->neighbours($space, 'pv.embedding', self::NEIGHBOURS);
        $rows = $this->db->rows(
            sprintf(
                'WITH sample AS MATERIALIZED (SELECT hash, embedding FROM "%1$s" ORDER BY hash LIMIT ' . self::SAMPLE . ')'
                . ' SELECT p.id, CASE WHEN h.facets && p.own::int[] THEN \'same\' ELSE \'other\' END, h.id, %4$s'
                . ' FROM unnest(:ids::bigint[], :own::text[]) AS p(id, own)'
                . ' JOIN "%2$s" AS px ON px.id = p.id JOIN "%1$s" AS pv ON pv.hash = px.vhash'
                . ' CROSS JOIN LATERAL (%5$s) AS n'
                . ' JOIN "%2$s" AS x ON x.vhash = n.hash JOIN "%3$s" AS h ON h.id = x.id'
                . ' WHERE n.hash <> pv.hash AND n.distance <= :distance AND h.facets && :visible::int[]'
                . ' ORDER BY p.id, n.distance, h.id',
                $vectors,
                $index['text'],
                $index['table'],
                $price,
                $near
            ),
            [
                ':ids' => $this->db->arrayLiteral(array_keys($own)),
                ':own' => $this->db->arrayLiteral($own),
                ':visible' => $this->visible($index),
                ':distance' => 1 - $this->settings->minSimilarity(),
            ]
        );
        foreach ($rows as [$id, $list, $candidate, $value]) {
            if (!$fromSample || $list === 'other') {
                $found[(int)$id][$list][] = [(int)$candidate, $value === null ? null : (float)$value];
            }
        }
    }

    /**
     * A product is also in every parent of its category; the deepest ones say best what kind of product it is
     *
     * @param string[] $facets Numbers of the filter values of the product
     * @param array<int, int|string> $categories Number of a filter value => category id
     * @return string[]
     */
    private function deepest(array $facets, array $categories, array $levels): array
    {
        $byLevel = [];
        foreach ($facets as $number) {
            if (isset($categories[(int)$number])) {
                $byLevel[$levels[(int)$categories[(int)$number]] ?? 0][] = $number;
            }
        }
        return $byLevel ? $byLevel[max(array_keys($byLevel))] : [];
    }

    private function visible(array $index): string
    {
        $visibility = $this->store->dictionary($index['table'])['visibility'] ?? [];
        return $this->db->arrayLiteral(array_values(array_intersect_key($visibility, ['2' => 1, '4' => 1])));
    }

    /**
     * The price a guest sees
     */
    private function price(array $index): string
    {
        $slots = $this->store->slots($index['table']);
        $prices = array_filter(array_keys($slots), static fn ($field) => str_starts_with((string)$field, 'price_0_'));
        return (new Columns($slots, $index['mapping']))->number((string)reset($prices));
    }
}
