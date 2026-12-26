<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Query;

use Genaker\PgSearch\Model\Db;
use Genaker\PgSearch\Model\Index\Store;
use Genaker\PgSearch\Model\Sales\BestSellers;
use Genaker\PgSearch\Model\Vector\Nearest;

/**
 * Answers an OpenSearch search request from the Postgres tables of an index and returns the answer in the shape of
 * an OpenSearch response: the page of ids with scores, the total, and the counts for layered navigation.
 *
 * The matching documents are found once. The page, the total, the price statistics and the counts of the filter
 * values are all taken from that one result in the same statement.
 */
class Executor
{
    private const DEFAULT_SIZE = 10;
    /** The table is gone, or a replica stopped the query to remove it */
    private const INDEX_REPLACED = ['42P01', '40001'];
    private const STATS = 'count(%1$s), min(%1$s), max(%1$s), avg(%1$s), sum(%1$s), stddev_pop(%1$s), var_pop(%1$s)';

    /** @var array<string, mixed> Parts of answers within one page load: Magento asks the same query several times */
    private array $memo = [];

    public function __construct(
        private readonly Db $db,
        private readonly Store $store,
        private readonly Compiler $compiler,
        private readonly Nearest $nearest,
        private readonly BestSellers $bestSellers,
        private readonly Typos $typos
    ) {
    }

    public function search(array $request): array
    {
        try {
            return $this->answer($request);
        } catch (\PDOException $e) {
            if (!in_array((string)$e->getCode(), self::INDEX_REPLACED, true)) {
                throw $e;
            }
            // A full reindex has just put new tables in place of the ones this request began with
            $this->forget();
            return $this->answer($request);
        }
    }

    /**
     * Documents have changed, so earlier answers are out of date
     */
    public function forget(): void
    {
        $this->memo = [];
        $this->store->forget();
        $this->nearest->forget();
    }

    private function answer(array $request): array
    {
        $started = microtime(true);
        $index = $this->store->resolve((string)($request['index'] ?? ''));
        $body = (array)($request['body'] ?? []);
        if ($index === null) {
            return $this->response([], 0, [], $started);
        }
        $dictionary = $this->store->dictionary($index['table']);
        $sets = ($index['meta']['sets'] ?? false) ? $index['sets'] : '';
        $columns = new Columns($this->store->slots($index['table']), $index['mapping'], $sets);
        $query = (array)($body['query'] ?? []);
        $text = $this->compiler->searchText($query);
        $key = hash('xxh128', $index['table'] . json_encode([$body['query'] ?? null]));
        $compile = function (array $near) use ($query, $index, $dictionary, $columns, $text): array {
            $compiled = $this->compiler->compile($query, $index['meta'], $dictionary, $columns, $near);
            $compiled['near'] = $near;
            // Who types an article number wants that product and not a popular one
            $compiled['sales'] = !$this->nearest->isCode(trim($text));
            return $compiled;
        };
        // Once a search found nothing and products with a typo took its place, they answer the rest of the page too
        $compiled = $compile(($this->memo[$key . 'typos'] ?? []) ?: $this->nearest->find($index, $text));
        $size = (int)($request['size'] ?? $body['size'] ?? self::DEFAULT_SIZE);
        $from = (int)($request['from'] ?? $body['from'] ?? 0);
        $fields = array_values(array_diff(
            array_merge((array)($body['stored_fields'] ?? []), (array)($body['fields'] ?? [])),
            ['_id', '_score', '_none_']
        ));
        $facetFields = $index['meta']['facets'] ?? [];
        $termFields = $otherTermFields = $statFields = $histograms = [];
        foreach ((array)($body['aggregations'] ?? $body['aggs'] ?? []) as $name => $definition) {
            $type = (string)array_key_first((array)$definition);
            $field = $columns->base((string)($definition[$type]['field'] ?? ''));
            if ($type === 'terms') {
                // On a category page Magento asks only for the categories right under it
                $only = $definition[$type]['include'] ?? null;
                $only = is_array($only) ? array_fill_keys(array_map('strval', $only), true) : null;
                $termFields[$name] = [$field, (int)($definition[$type]['size'] ?? 10), $only];
                if (!in_array($field, $facetFields, true)) {
                    $otherTermFields[] = $field;
                }
            } elseif ($type === 'histogram') {
                $histograms[$name] = [$field, (float)($definition[$type]['interval'] ?? 1)];
            } else {
                $statFields[$name] = $field;
            }
        }
        $pageKey = $key . hash('xxh128', json_encode([$body['sort'] ?? null, $size, $from, $fields]));
        $wanted = [
            'page' => $size > 0 && !isset($this->memo[$pageKey]),
            'total' => !isset($this->memo[$key . 'total']),
            'facets' => count($otherTermFields) < count($termFields) && !isset($this->memo[$key . 'facets']),
            'stats' => array_values(array_unique(array_filter(
                $statFields,
                fn (string $field) => !isset($this->memo[$key . 'stats' . $field])
            ))),
        ];
        if ($wanted['page'] || $wanted['total'] || $wanted['facets'] || $wanted['stats']) {
            $found = $this->find($index, $columns, $compiled, (array)($body['sort'] ?? []), $size, $from, $fields, $wanted);
            if ($found['total'] === 0 && $wanted['total'] && !isset($this->memo[$key . 'typos'])) {
                $this->memo[$key . 'typos'] = $this->typos->find($index, $text, $this->compiler->searchesAllWords($query));
                if ($this->memo[$key . 'typos']) {
                    $compiled = $compile($this->memo[$key . 'typos']);
                    $found = $this->find($index, $columns, $compiled, (array)($body['sort'] ?? []), $size, $from, $fields, $wanted);
                }
            }
            if ($wanted['page']) {
                $this->memo[$pageKey] = $found['hits'];
            }
            $this->memo[$key . 'total'] = $found['total'];
            if ($wanted['facets']) {
                $this->memo[$key . 'facets'] = $found['facets'];
            }
            foreach ($found['stats'] as $field => $stats) {
                $this->memo[$key . 'stats' . $field] = $stats;
                $this->memo[$key . 'whole' . $field] = $found['whole'][$field] ?? [];
            }
        }
        $aggregations = [];
        foreach ($statFields as $name => $field) {
            $aggregations[$name] = $this->memo[$key . 'stats' . $field];
        }
        foreach ($histograms as $name => [$field, $interval]) {
            $histogramKey = $key . 'histogram' . $field . $interval;
            $this->memo[$histogramKey] ??= $this->fromWholeNumbers($this->memo[$key . 'whole' . $field] ?? null, $interval)
                ?? $this->histogram($index, $columns, $compiled, $field, $interval);
            $aggregations[$name] = $this->memo[$histogramKey];
        }
        if ($termFields) {
            $counts = $this->facetCounts($this->memo[$key . 'facets'] ?? [], $dictionary);
            if ($otherTermFields) {
                sort($otherTermFields);
                $otherKey = $key . 'terms' . implode(',', $otherTermFields);
                $this->memo[$otherKey] ??= $this->termCounts($index, $columns, $compiled, $otherTermFields);
                $counts += $this->memo[$otherKey];
            }
            foreach ($termFields as $name => [$field, $limit, $only]) {
                $values = $counts[$field] ?? [];
                $values = $only === null ? $values : array_intersect_key($values, $only);
                arsort($values);
                $buckets = [];
                foreach (array_slice($values, 0, max(1, $limit), true) as $value => $count) {
                    $buckets[] = ['key' => is_numeric($value) ? $value + 0 : (string)$value, 'doc_count' => $count];
                }
                $aggregations[$name] = ['buckets' => $buckets];
            }
        }
        return $this->response($size > 0 ? $this->memo[$pageKey] : [], $this->memo[$key . 'total'], $aggregations, $started);
    }

    /**
     * One statement: the matching documents with only the values that are needed, then every wanted part of the answer
     * as rows marked with a number: 0 a hit of the page, 1 the total with the statistics, 2 a count of a filter value.
     *
     * @return array{hits: array, total: int, facets: array, stats: array, whole: array}
     */
    private function find(
        array $index,
        Columns $columns,
        array $compiled,
        array $sort,
        int $size,
        int $from,
        array $fields,
        array $wanted
    ): array {
        [$keys, $order] = $this->order($sort, $columns);
        // Sales count only where relevance decides: not in a category, and not when the customer sorts by price or name
        $sales = $wanted['page'] && $compiled['sales'] && $compiled['score'] !== '0' && str_contains($order, '_score')
            ? $this->bestSellers->table()
            : '';
        $boost = $sales === '' ? '' : ' * COALESCE(s.boost, 1)';
        $select = 'h.id, ' . ($compiled['near'] && $wanted['page']
            ? $compiled['score'] . ' AS _words'
            : ($boost === '' ? $compiled['score'] : '(' . $compiled['score'] . ')' . $boost) . ' AS _score');
        $params = $compiled['whereParams'];
        $parts = [];
        $source = 'hits';
        if ($wanted['page']) {
            $params += $compiled['scoreParams'];
            $values = [];
            foreach ($keys as $position => $expression) {
                $select .= sprintf(', %s AS o%d', $expression, $position);
            }
            if ($compiled['near']) {
                // Places in the two lists are added up, because relevance and similarity have different scales. With the
                // small number 10 the first place in one list is worth more than poor places in both.
                $params[':places'] = $this->db->arrayLiteral($compiled['near']);
                $select .= ', n.place AS near' . ($boost === '' ? '' : ', COALESCE(s.boost, 1) AS boost');
                $source = '(SELECT hits.*, (CASE WHEN _words > 0'
                    . ' THEN 1.0 / (10 + rank() OVER (ORDER BY _words DESC)) ELSE 0 END'
                    . ' + COALESCE(1.0 / (10 + near), 0))' . ($boost === '' ? '' : ' * boost') . ' AS _score FROM hits) AS merged';
            }
            $texts = '';
            foreach ($fields as $position => $field) {
                if ($columns->isNumber((string)$field)) {
                    $select .= sprintf(', %s AS f%d', $columns->number((string)$field), $position);
                    $values[] = sprintf('page.f%d', $position);
                } else {
                    // Texts are read for the documents of the page only, after the page is chosen
                    $texts = sprintf(' LEFT JOIN "%s" AS px ON px.id = page.id', $index['text']);
                    $values[] = $columns->pageString((string)$field, 'px');
                }
            }
            $parts[] = sprintf(
                'SELECT 0 AS part, page.id AS a, page._score AS b, page.place AS c, %s AS d'
                . ' FROM (SELECT sorted.*, row_number() OVER () AS place'
                . ' FROM (SELECT * FROM %s ORDER BY %s LIMIT %d OFFSET %d) AS sorted) AS page%s',
                $values ? 'json_build_array(' . implode(', ', $values) . ')::text' : 'NULL::text',
                $source,
                $order,
                $size,
                $from,
                $texts
            );
        } else {
            $select = 'h.id, 0 AS _score';
        }
        $stats = [];
        foreach ($wanted['stats'] as $position => $field) {
            $select .= sprintf(', %s AS v%d', $columns->number($field), $position);
            $stats[] = sprintf(self::STATS, 'v' . $position);
            // Magento asks for a price histogram right after the statistics; whole numbers are enough to build it
            $parts[] = sprintf(
                'SELECT 3, floor(v%1$d)::bigint, NULL::float8, count(*), %1$d::text FROM hits WHERE v%1$d IS NOT NULL GROUP BY 2',
                $position
            );
        }
        $parts[] = sprintf(
            'SELECT 1, count(*), NULL::float8, NULL::bigint, %s FROM hits',
            $stats ? 'json_build_array(' . implode(', ', $stats) . ')::text' : 'NULL::text'
        );
        if ($wanted['facets']) {
            // When many products have the same set of filter values, it is faster to count the sets and open them after.
            // When most sets are different, as in a large mixed catalog, that takes twice as long as opening every row.
            if ($index['meta']['sets'] ?? false) {
                $select .= ', h.fs';
                $parts[] = sprintf(
                    'SELECT 2, value, NULL::float8, sum(n)::bigint, NULL::text'
                    . ' FROM (SELECT fs, count(*) AS n FROM hits GROUP BY fs) AS counted JOIN "%s" AS sets USING (fs),'
                    . ' unnest(sets.facets) AS value GROUP BY value',
                    $index['sets']
                );
            } else {
                $select .= ', h.facets';
                $parts[] = 'SELECT 2, value, NULL::float8, count(*), NULL::text'
                    . ' FROM (SELECT unnest(facets) AS value FROM hits) AS opened GROUP BY value';
            }
        }
        $rows = $this->db->rows(
            sprintf(
                'WITH hits AS MATERIALIZED (SELECT %s FROM %s WHERE %s) %s',
                $select,
                $this->from($index, $columns)
                    . ($wanted['page'] && $compiled['rank'] !== ''
                        ? ' LEFT JOIN (' . sprintf($compiled['rank'], $index['text']) . ') AS b ON b.id = h.id'
                        : '')
                    . ($source !== 'hits'
                        ? ' LEFT JOIN unnest(:places::bigint[]) WITH ORDINALITY AS n(id, place) ON n.id = h.id'
                        : '')
                    . ($sales === '' ? '' : sprintf(' LEFT JOIN "%s" AS s ON s.id = h.id', $sales)),
                $compiled['where'],
                implode(' UNION ALL ', $parts)
            ),
            $params
        );
        $found = ['hits' => [], 'total' => 0, 'facets' => [], 'stats' => [], 'whole' => []];
        foreach ($rows as [$part, $a, $b, $c, $d]) {
            if ((int)$part === 0) {
                $hit = ['_id' => (string)$a, '_score' => (float)$b, 'fields' => ['_id' => [(string)$a]]];
                foreach ($d === null ? [] : json_decode((string)$d, true) as $position => $value) {
                    $hit['fields'][$fields[$position]] = [$value];
                }
                $found['hits'][(int)$c] = $hit;
            } elseif ((int)$part === 1) {
                $found['total'] = (int)$a;
                foreach ($d === null ? [] : array_chunk(json_decode((string)$d, true), 7) as $position => $values) {
                    $found['stats'][$wanted['stats'][$position]] = $this->statistics($values);
                }
            } elseif ((int)$part === 2) {
                $found['facets'][(int)$a] = (int)$c;
            } else {
                $found['whole'][$wanted['stats'][(int)$d]][(int)$a] = (int)$c;
            }
        }
        ksort($found['hits']);
        $found['hits'] = array_values($found['hits']);
        return $found;
    }

    private function from(array $index, Columns $columns): string
    {
        return $columns->needsText()
            ? sprintf('"%s" AS h JOIN "%s" AS x ON x.id = h.id', $index['table'], $index['text'])
            : sprintf('"%s" AS h', $index['table']);
    }

    /**
     * OpenSearch puts documents without the sort value last in either direction, and so does this
     *
     * @return array{0: string[], 1: string} Expressions to sort by, and the ORDER BY over their names
     */
    private function order(array $sort, Columns $columns): array
    {
        $keys = [];
        $order = [];
        $byId = false;
        $add = static function (string $expression, string $direction) use (&$keys, &$order): void {
            $order[] = sprintf('o%d %s NULLS LAST', count($keys), $direction);
            $keys[] = $expression;
        };
        foreach (array_is_list($sort) ? $sort : [$sort] as $item) {
            foreach (is_array($item) ? $item : [(string)$item => 'asc'] as $field => $options) {
                $direction = strtolower((string)(is_array($options) ? ($options['order'] ?? 'asc') : $options)) === 'desc'
                    ? 'DESC'
                    : 'ASC';
                $script = is_array($options) ? (string)($options['script']['source'] ?? '') : '';
                $names = is_array($options) ? (array)($options['script']['params']['sortFieldNames'] ?? []) : [];
                if ($field === '_score') {
                    $order[] = '_score ' . $direction;
                } elseif ($field === '_id' || ($field === '_script' && str_contains($script, "'_id'"))) {
                    $order[] = 'id ' . $direction;
                    $byId = true;
                } elseif ($field === '_script' && $names) {
                    $add(sprintf('LEAST(%s)', implode(', ', array_map(fn ($name) => $columns->number((string)$name), $names))), $direction);
                } elseif ($field !== '_script') {
                    $unmappedNumber = is_array($options) && isset($options['unmapped_type']);
                    $add(
                        $columns->isNumber((string)$field) || $unmappedNumber
                            ? $columns->number((string)$field)
                            : $columns->sortString((string)$field),
                        $direction
                    );
                }
            }
        }
        if (!$order) {
            $order[] = '_score DESC';
        }
        if (!$byId) {
            $order[] = 'id ASC';
        }
        return [$keys, implode(', ', $order)];
    }

    /**
     * @param array<int, int> $numbers Number of a filter value => documents that have it
     * @return array<string, array<string, int>> Field => value => documents
     */
    private function facetCounts(array $numbers, array $dictionary): array
    {
        $counts = [];
        foreach ($dictionary as $field => $values) {
            foreach ($values as $value => $number) {
                if (isset($numbers[$number])) {
                    $counts[$field][$value] = $numbers[$number];
                }
            }
        }
        return $counts;
    }

    /**
     * Counts by a field that is not part of layered navigation: its values are kept with the text
     *
     * @param string[] $fields
     * @return array<string, array<string, int>> Field => value => documents
     */
    private function termCounts(array $index, Columns $columns, array $compiled, array $fields): array
    {
        $terms = $columns->terms();
        $rows = $this->db->rows(
            sprintf(
                'SELECT token, count(*) FROM %s, unnest(%s) AS token'
                . " WHERE %s AND split_part(token, '=', 1) = ANY(:fields::text[]) GROUP BY token",
                $this->from($index, $columns),
                $terms,
                $compiled['where']
            ),
            $compiled['whereParams'] + [':fields' => $this->db->arrayLiteral($fields)]
        );
        $counts = [];
        foreach ($rows as [$token, $count]) {
            [$field, $value] = explode('=', (string)$token, 2);
            $counts[$field][$value] = (int)$count;
        }
        return $counts;
    }

    private function statistics(array $row): array
    {
        $number = static fn ($value) => $value === null ? null : (float)$value;
        return [
            'count' => (int)$row[0],
            'min' => $number($row[1]),
            'max' => $number($row[2]),
            'avg' => $number($row[3]),
            'sum' => (float)$row[4],
            'std_deviation' => $number($row[5]),
            'variance' => $number($row[6]),
        ];
    }

    /**
     * @param array<int, int>|null $whole Value rounded down => documents, when the statistics of the field were taken
     */
    private function fromWholeNumbers(?array $whole, float $interval): ?array
    {
        if ($whole === null || $interval < 1 || floor($interval) !== $interval) {
            return null;
        }
        $counts = [];
        foreach ($whole as $value => $count) {
            $bucket = (string)(floor($value / $interval) * $interval);
            $counts[$bucket] = ($counts[$bucket] ?? 0) + $count;
        }
        ksort($counts, SORT_NUMERIC);
        $buckets = [];
        foreach ($counts as $bucket => $count) {
            $buckets[] = ['key' => (float)$bucket, 'doc_count' => $count];
        }
        return ['buckets' => $buckets];
    }

    private function histogram(array $index, Columns $columns, array $compiled, string $field, float $interval): array
    {
        $interval = $interval > 0 ? $interval : 1.0;
        $rows = $this->db->rows(
            sprintf(
                'SELECT floor(v / %1$F) * %1$F AS bucket, count(*) FROM (SELECT %2$s AS v FROM %3$s WHERE %4$s) AS vals'
                . ' WHERE v IS NOT NULL GROUP BY bucket ORDER BY bucket',
                $interval,
                $columns->number($field),
                $this->from($index, $columns),
                $compiled['where']
            ),
            $compiled['whereParams']
        );
        $buckets = [];
        foreach ($rows as [$bucket, $count]) {
            $buckets[] = ['key' => (float)$bucket, 'doc_count' => (int)$count];
        }
        return ['buckets' => $buckets];
    }

    private function response(array $hits, int $total, array $aggregations, float $started): array
    {
        $scores = array_column($hits, '_score');
        return [
            'took' => (int)round((microtime(true) - $started) * 1000),
            'timed_out' => false,
            'hits' => [
                'total' => ['value' => $total, 'relation' => 'eq'],
                'max_score' => $scores ? max($scores) : null,
                'hits' => $hits,
            ],
            'aggregations' => $aggregations,
        ];
    }
}
