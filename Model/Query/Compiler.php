<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Query;

use Magento\Framework\Exception\LocalizedException;
use Genaker\PgSearch\Model\Db;
use Genaker\PgSearch\Model\Index\ParadeDb;
use Genaker\PgSearch\Model\Text\Token;
use Genaker\PgSearch\Model\Text\Words;

/**
 * Translates the query part of an OpenSearch request, as Magento writes it, into a SQL condition over the tables of
 * one search index, and the text clauses into a relevance expression.
 */
class Compiler
{
    private const SEARCH_ALL = '_search';
    private const RANKED = 1000;

    private array $whereParams = [];

    /** @var array<string, string> Words to look for => the parameter that holds them */
    private array $phrases = [];
    private array $scoreParams = [];
    private array $scores = [];
    private array $ranked = [];
    private array $meta = [];
    private array $dictionary = [];
    private array $near = [];
    private Columns $columns;
    private int $counter = 0;

    public function __construct(
        private readonly Db $db,
        private readonly Token $token,
        private readonly Words $words,
        private readonly ParadeDb $paradeDb
    ) {
    }

    /**
     * @param array $meta Text search configuration, weight classes and layered navigation fields of the index
     * @param array<string, array<string, int>> $dictionary Field => value => number of the value in the index
     * @param int[] $near Products with a close meaning, which are found along with the ones that have the words
     * @return array{where: string, score: string, rank: string, whereParams: array, scoreParams: array} "rank" is a
     * subquery with the best documents by BM25, or an empty string
     */
    public function compile(array $query, array $meta, array $dictionary, Columns $columns, array $near = []): array
    {
        $this->whereParams = $this->phrases = $this->scoreParams = $this->scores = $this->ranked = [];
        $this->meta = $meta;
        $this->dictionary = $dictionary;
        $this->columns = $columns;
        $this->near = $near;
        $where = $query ? $this->nodes($query, true) : [];
        $rank = '';
        if ($this->ranked) {
            // Only the walk over the index is fast: scoring the found documents one by one takes 0.2 ms for each
            $this->scoreParams[':rank'] = implode(' ', array_keys($this->ranked));
            // The index has only the products that customers see, and Postgres takes it only for a query that says so
            $visible = empty($this->meta['hidden']) ? '' : 'NOT hidden';
            if (($this->meta['ranking'] ?? '') === ParadeDb::NAME) {
                // A greater score is better there, and a smaller distance here
                $rank = sprintf(
                    'SELECT id, -%1$s AS distance FROM "%2$s" WHERE %3$s%5$s ORDER BY %1$s DESC LIMIT %4$d',
                    $this->paradeDb->score(),
                    '%s',
                    $this->paradeDb->match(':rank', $this->meta['weights'] ?? []),
                    self::RANKED,
                    $visible === '' ? '' : ' AND ' . $visible
                );
            } else {
                $distance = sprintf("body <@> to_bm25query(:rank::text, '%s')", $this->meta['bm25']);
                $rank = sprintf(
                    'SELECT id, %1$s AS distance FROM "%2$s"%4$s ORDER BY %1$s LIMIT %3$d',
                    $distance,
                    '%s',
                    self::RANKED,
                    $visible === '' ? '' : ' WHERE ' . $visible
                );
            }
            array_unshift($this->scores, 'COALESCE(-b.distance, 0)');
        }
        return [
            'where' => $where ? implode(' AND ', $where) : 'TRUE',
            'score' => $this->scores ? implode(' + ', $this->scores) : '0',
            'rank' => $rank,
            'whereParams' => $this->whereParams,
            'scoreParams' => $this->scoreParams,
        ];
    }

    /**
     * What the customer typed, when the request is a search by words
     */
    public function searchText(array $clauses): string
    {
        return (string)($this->searchClause($clauses)['query'] ?? '');
    }

    /**
     * Whether the search by words asks for all the words, and not for any of them
     */
    public function searchesAllWords(array $clauses): bool
    {
        return self::isAllWords($this->searchClause($clauses));
    }

    /**
     * @return array The clause of the search by words: query, operator, minimum_should_match. Empty when there is none
     */
    private function searchClause(array $clauses): array
    {
        foreach ($clauses as $key => $clause) {
            if (!is_array($clause)) {
                continue;
            }
            $found = $key === 'match' && isset($clause[self::SEARCH_ALL])
                ? (array)$clause[self::SEARCH_ALL]
                : $this->searchClause($clause);
            if ((string)($found['query'] ?? '') !== '') {
                return $found;
            }
        }
        return [];
    }

    private static function isAllWords(array $spec): bool
    {
        return strtolower((string)($spec['operator'] ?? '')) === 'and'
            || (string)($spec['minimum_should_match'] ?? '') === '100%';
    }

    /**
     * OpenSearch accepts one clause or a list of clauses in the same place
     *
     * @return string[]
     */
    private function nodes(array $clauses, bool $scoring): array
    {
        $conditions = [];
        if (array_is_list($clauses)) {
            foreach ($clauses as $clause) {
                array_push($conditions, ...$this->nodes((array)$clause, $scoring));
            }
            return $conditions;
        }
        foreach ($clauses as $type => $body) {
            $conditions[] = $this->node((string)$type, $body, $scoring);
        }
        return $conditions;
    }

    private function node(string $type, mixed $body, bool $scoring): string
    {
        $body = is_object($body) ? (array)$body : $body;
        switch ($type) {
            case 'bool':
                return $this->bool((array)$body, $scoring);
            case 'match_all':
                return 'TRUE';
            case 'term':
            case 'terms':
                return $this->terms((array)$body);
            case 'range':
                return $this->range((array)$body);
            case 'wildcard':
                return $this->wildcard((array)$body);
            case 'match':
            case 'match_phrase':
            case 'match_phrase_prefix':
                return $this->text($type, (array)$body, $scoring);
            case 'ids':
                return $this->ids((array)($body['values'] ?? []));
            default:
                throw new LocalizedException(__('The PostgreSQL search engine cannot translate the "%1" clause.', $type));
        }
    }

    private function bool(array $bool, bool $scoring): string
    {
        $all = [];
        foreach (['must' => $scoring, 'filter' => false] as $key => $scored) {
            foreach ($this->nodes((array)($bool[$key] ?? []), $scored) as $condition) {
                $all[] = $condition;
            }
        }
        foreach ($this->nodes((array)($bool['must_not'] ?? []), false) as $condition) {
            $all[] = 'NOT COALESCE(' . $condition . ', FALSE)';
        }
        $any = $this->nodes((array)($bool['should'] ?? []), $scoring);
        $required = (int)($bool['minimum_should_match'] ?? ($all ? 0 : 1));
        if ($any && $required > 0 && $this->near && $this->searchText($bool['should']) !== '') {
            $any[] = sprintf('%s = ANY(%s::bigint[])', $this->columns->textId(), $this->bind($this->db->arrayLiteral($this->near)));
        }
        if ($any && $required > 0) {
            // Postgres expects more products with every repeated condition, and with many it reads the whole table
            $all[] = '(' . implode(' OR ', array_unique($any)) . ')';
        }
        return $all ? '(' . implode(' AND ', $all) . ')' : 'TRUE';
    }

    private function ids(array $ids): string
    {
        return sprintf('h.id = ANY(%s::bigint[])', $this->bind($this->db->arrayLiteral(array_map('intval', $ids))));
    }

    private function terms(array $body): string
    {
        $conditions = [];
        foreach ($body as $field => $value) {
            $values = is_array($value) && !isset($value['value']) ? $value : [$value['value'] ?? $value];
            $field = $this->columns->base((string)$field);
            if ($field === '_id') {
                $conditions[] = $this->ids($values);
                continue;
            }
            if ($this->columns->isMeasure($field)) {
                $conditions[] = $this->equals($field, $values);
                continue;
            }
            $facet = in_array($field, $this->meta['facets'] ?? [], true);
            $found = [];
            foreach ($values as $item) {
                $tokenValue = $this->token->value($item);
                if ($tokenValue === null) {
                    continue;
                }
                if (!$facet) {
                    $found[] = $this->token->of($field, $tokenValue);
                } elseif (isset($this->dictionary[$field][$tokenValue])) {
                    // A value that the dictionary does not know is in no document
                    $found[] = $this->dictionary[$field][$tokenValue];
                }
            }
            if (!$found) {
                $conditions[] = 'FALSE';
            } elseif ($facet) {
                $conditions[] = $this->columns->facet($found);
            } else {
                $conditions[] = sprintf('%s && %s::text[]', $this->columns->terms(), $this->bind($this->db->arrayLiteral($found)));
            }
        }
        return $conditions ? implode(' AND ', $conditions) : 'TRUE';
    }

    private function equals(string $field, array $values): string
    {
        $numbers = [];
        foreach ($values as $value) {
            $number = $this->columns->isDate($field) ? $this->token->time($value) : $value;
            if ($this->token->isNumber($number)) {
                $numbers[] = $number;
            }
        }
        return $numbers
            ? sprintf('%s = ANY(%s::float8[])', $this->columns->number($field), $this->bind($this->db->arrayLiteral($numbers)))
            : 'FALSE';
    }

    private function range(array $body): string
    {
        $conditions = [];
        foreach ($body as $field => $bounds) {
            foreach (['gte' => '>=', 'gt' => '>', 'lte' => '<=', 'lt' => '<'] as $key => $operator) {
                if (!isset($bounds[$key]) || $bounds[$key] === '') {
                    continue;
                }
                if ($this->columns->isDate((string)$field)) {
                    $bounds[$key] = $this->token->time($bounds[$key]);
                    if ($bounds[$key] === null) {
                        $conditions[] = 'FALSE';
                        continue;
                    }
                }
                $conditions[] = $this->token->isNumber($bounds[$key])
                    ? sprintf('%s %s %s::float8', $this->columns->number((string)$field), $operator, $this->bind((string)$bounds[$key]))
                    : sprintf('%s %s %s', $this->columns->string((string)$field), $operator, $this->bind((string)$bounds[$key]));
            }
        }
        return $conditions ? implode(' AND ', $conditions) : 'TRUE';
    }

    private function wildcard(array $body): string
    {
        $conditions = [];
        foreach ($body as $field => $pattern) {
            $pattern = is_array($pattern) ? (string)($pattern['value'] ?? '') : (string)$pattern;
            $like = strtr(addcslashes($pattern, '\\%_'), ['*' => '%', '?' => '_']);
            $conditions[] = sprintf('%s ILIKE %s', $this->columns->string((string)$field), $this->bind($like));
        }
        return $conditions ? implode(' AND ', $conditions) : 'TRUE';
    }

    private function text(string $type, array $body, bool $scoring): string
    {
        $conditions = [];
        foreach ($body as $field => $spec) {
            $spec = is_array($spec) ? $spec : ['query' => $spec];
            $field = $this->columns->base((string)$field);
            $words = $this->words->split((string)($spec['query'] ?? ''));
            if (!$words) {
                $conditions[] = 'FALSE';
                continue;
            }
            $class = $field === self::SEARCH_ALL ? '' : ($this->meta['classes'][$field] ?? null);
            if ($class === null && ($this->columns->isMeasure($field) || $this->columns->isNumber($field))) {
                $conditions[] = $this->equals($field, [$spec['query'] ?? '']);
                continue;
            }
            if ($class === null) {
                $like = '%' . addcslashes(implode(' ', $words), '\\%_') . '%';
                $conditions[] = sprintf('%s ILIKE %s', $this->columns->string($field), $this->bind($like));
                continue;
            }
            $tsquery = $this->tsquery($type, $words, $class, $spec);
            $config = $this->columns->quote((string)($this->meta['cfg'] ?? 'simple'));
            // Magento repeats a phrase for every field. With one parameter bool() sees that the conditions are the same.
            $phrase = $this->phrases[$tsquery] ??= $this->bind($tsquery);
            $conditions[] = sprintf('%s @@ to_tsquery(%s::regconfig, %s)', $this->columns->vector(), $config, $phrase);
            if ($scoring && !empty($this->meta['bm25']) && $type === 'match') {
                // Every field is in the text that BM25 ranks, so its clauses add only the words
                $this->ranked += array_fill_keys($words, true);
            } elseif ($scoring) {
                $name = ':s' . (++$this->counter);
                $this->scoreParams[$name] = $tsquery;
                $this->scores[] = sprintf(
                    "ts_rank_cd('%s'::float4[], %s, to_tsquery(%s::regconfig, %s), 33) * %F",
                    $this->weights(),
                    $this->columns->vector(),
                    $config,
                    $name,
                    (float)($spec['boost'] ?? 1)
                );
            }
        }
        return $conditions ? implode(' AND ', $conditions) : 'TRUE';
    }

    /**
     * @param string[] $words Words with letters and digits only, so they need no escaping in a text query
     */
    private function tsquery(string $type, array $words, string $class, array $spec): string
    {
        if ($type === 'match') {
            return implode(self::isAllWords($spec) ? ' & ' : ' | ', array_map(static fn (string $word) => $word . ($class ? ':' . $class : ''), $words));
        }
        $last = count($words) - 1;
        foreach ($words as $position => $word) {
            $prefix = $type === 'match_phrase_prefix' && $position === $last ? '*' : '';
            $words[$position] = $word . ($prefix . $class !== '' ? ':' . $prefix . $class : '');
        }
        return implode(' <-> ', $words);
    }

    /**
     * Weights of the classes in the order Postgres expects: D, C, B, A
     */
    private function weights(): string
    {
        $weights = ($this->meta['weights'] ?? []) + ['A' => 1.0, 'B' => 0.4, 'C' => 0.2, 'D' => 0.1];
        return sprintf('{%F,%F,%F,%F}', $weights['D'], $weights['C'], $weights['B'], $weights['A']);
    }

    private function bind(string $value): string
    {
        $name = ':w' . (++$this->counter);
        $this->whereParams[$name] = $value;
        return $name;
    }
}
