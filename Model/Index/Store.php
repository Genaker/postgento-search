<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Index;

use Genaker\PgSearch\Model\Db;
use Genaker\PgSearch\Model\Query\Columns;
use Genaker\PgSearch\Model\Vector\DocumentText;
use Genaker\PgSearch\Model\Vector\Settings;
use Magento\Directory\Helper\Data as Directory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Keeps every search index in Postgres tables. A registry table remembers the field types of each index and the
 * alias under which Magento reads it, as OpenSearch does: a full reindex fills new tables and then moves the alias.
 *
 * An index is two tables with the same ids. A category page reads the filter values, the price and the position of
 * every product in the category, so these live in a narrow table of their own, about 150 bytes a product: a column
 * for each number or text to sort by, and the number of the set of filter values. The text to search in and the strings
 * are read for few products and live in the second table. Smaller tables beside them hold the sets of filter values, the
 * numbers of the values and the numbers of the columns.
 */
class Store
{
    private const REGISTRY = 'pgsearch_index';
    private const PREFIX = 'pgsearch_';
    private const DEFAULT_CONFIG = 'simple';
    /** Share of different sets of filter values from which counting the sets first costs more than it saves */
    private const MOSTLY_DIFFERENT = 0.2;
    /** Memory for building an index. With the usual 64 MB the index over exact values takes half as long again. */
    private const BUILD_MEMORY = '256MB';

    /** @var array<string, array|null> */
    private array $resolved = [];

    /** @var array<string, array<string, array<string, int>>> Table => field => value => number of the value */
    private array $dictionary = [];

    /** @var array<string, array<string, int>> Table => field to sort or to compare by => the number of its column */
    private array $slots = [];

    public function __construct(
        private readonly Db $db,
        private readonly DocumentSplitter $splitter,
        private readonly SearchWeights $searchWeights,
        private readonly FacetFields $facetFields,
        private readonly Ranking $ranking,
        private readonly Settings $vectors,
        private readonly DocumentText $documentText,
        private readonly StoreManagerInterface $stores,
        private readonly ScopeConfigInterface $config
    ) {
    }

    public function isAvailable(): bool
    {
        $this->createRegistry();
        return true;
    }

    public function create(string $index, array $settings): void
    {
        $this->createRegistry();
        $language = $settings['settings']['analysis']['filter']['default_stemmer']['language'] ?? '';
        // With another search engine only vectors use this index, so it has nothing to search by words with
        $ranking = $this->vectors->isSearchEngine() ? $this->ranking->engine() : '';
        $meta = [
            'cfg' => $this->textConfig((string)$language),
            'locale' => $this->locale($index),
            'classes' => [],
            'weights' => [],
            'facets' => $this->facetFields->list(),
            'search' => $this->vectors->isSearchEngine(),
            'ranking' => $ranking,
            // pg_textsearch ranks one text of a document, ParadeDB the texts of its weight classes apart
            'body' => $ranking === Ranking::TEXTSEARCH,
            'vector' => $this->vectors->needsVectors(),
            // Indexes that were made before hidden products were added do not have the column
            'hidden' => $this->vectors->isSearchEngine(),
        ];
        $this->db->run(
            sprintf('INSERT INTO "%s" (name, meta) VALUES (?, ?::jsonb) ON CONFLICT (name) DO NOTHING', $this->registry()),
            [$index, json_encode($meta)]
        );
        $table = $this->table($index);
        $this->db->run(sprintf(
            'CREATE TABLE IF NOT EXISTS "%s" (id bigint PRIMARY KEY, fs int NOT NULL, facets int[] NOT NULL, vals float8[])',
            $table
        ));
        $this->db->run(sprintf(
            'CREATE TABLE IF NOT EXISTS "%s" (fs serial PRIMARY KEY, key uuid NOT NULL UNIQUE, facets int[] NOT NULL)',
            $this->part($table, 's')
        ));
        $this->db->run(sprintf(
            'CREATE TABLE IF NOT EXISTS "%s" (id bigint PRIMARY KEY, terms text[] NOT NULL, strs jsonb NOT NULL,'
            . " fts tsvector NOT NULL, body text NOT NULL DEFAULT '',"
            . ' vtext text, vhash uuid, hidden boolean NOT NULL DEFAULT false%s)',
            $this->part($table, 'x'),
            $ranking === ParadeDb::NAME ? ', ' . implode(' text, ', array_keys(ParadeDb::COLUMNS)) . ' text' : ''
        ));
        $this->db->run(sprintf(
            'CREATE TABLE IF NOT EXISTS "%s" (id serial PRIMARY KEY, field text NOT NULL, value text NOT NULL,'
            . ' UNIQUE (field, value))',
            $this->part($table, 'd')
        ));
        $this->db->run(sprintf(
            'CREATE TABLE IF NOT EXISTS "%s" (slot serial PRIMARY KEY, field text NOT NULL UNIQUE)',
            $this->part($table, 'n')
        ));
        $this->forget();
    }

    /**
     * The language of the store view, whose number stands before the version: magento2_product_1_v5
     */
    private function locale(string $index): string
    {
        $storeId = preg_match('/_(\d+)_v\d+$/', $index, $found) === 1 ? (int)$found[1] : null;
        $scope = isset($this->stores->getStores()[$storeId])
            ? [ScopeInterface::SCOPE_STORES, $storeId]
            : [ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null];
        return (string)$this->config->getValue(Directory::XML_PATH_DEFAULT_LOCALE, ...$scope) ?: 'root';
    }

    public function drop(string $index): void
    {
        $table = $this->table($index);
        $this->db->run(sprintf(
            'DROP TABLE IF EXISTS "%s", "%s", "%s", "%s", "%s"',
            $table,
            $this->part($table, 'x'),
            $this->part($table, 's'),
            $this->part($table, 'd'),
            $this->part($table, 'n')
        ));
        if ($this->hasRegistry()) {
            $this->db->run(sprintf('DELETE FROM "%s" WHERE name = ?', $this->registry()), [$index]);
        }
        $this->forget();
    }

    public function exists(string $index): bool
    {
        return $this->hasRegistry()
            && (bool)$this->db->value(sprintf('SELECT 1 FROM "%s" WHERE name = ?', $this->registry()), [$index]);
    }

    /**
     * @return string[] Indexes that the alias points to
     */
    public function aliasIndexes(string $alias): array
    {
        if (!$this->hasRegistry()) {
            return [];
        }
        $rows = $this->db->rows(sprintf('SELECT name FROM "%s" WHERE alias = ? ORDER BY name', $this->registry()), [$alias]);
        return array_column($rows, 0);
    }

    /**
     * Moves the alias to a filled index. That is the end of a reindex, so the indexes of the tables are built here:
     * building them over loaded rows is several times faster than keeping them up to date during the load.
     */
    public function moveAlias(string $alias, string $newIndex, string $oldIndex = ''): void
    {
        $table = $this->table($newIndex);
        $text = $this->part($table, 'x');
        $this->db->value(
            "SELECT set_config('maintenance_work_mem', ?, false)"
            . " WHERE pg_size_bytes(current_setting('maintenance_work_mem')) < pg_size_bytes(?)",
            [self::BUILD_MEMORY, self::BUILD_MEMORY]
        );
        $row = $this->row($newIndex);
        $searched = $row['meta']['search'] ?? true;
        $shared = $searched && $this->hasSharedSets($table);
        $columns = [
            [$shared ? $this->part($table, 's') : $table, 'gin (facets)', 'v'],
            [$text, 'gin (terms)', 't'],
            [$text, 'gin (fts)', 'f'],
            ...($shared ? [[$table, 'btree (fs)', 's']] : []),
        ];
        foreach ($searched ? $columns : [] as [$on, $column, $suffix]) {
            $this->db->run(sprintf(
                'CREATE INDEX IF NOT EXISTS "%s" ON "%s" USING %s',
                $this->part($table, 'i' . $suffix),
                $on,
                $column
            ));
        }
        if (!empty($row['meta']['vector'])) {
            $this->db->run(sprintf('CREATE INDEX IF NOT EXISTS "%s" ON "%s" (vhash)', $this->part($table, 'ih'), $text));
        }
        $ranking = $row['meta']['ranking'] ?? (empty($row['meta']['body']) ? '' : Ranking::TEXTSEARCH);
        if ($ranking !== '') {
            $name = $this->part($table, 'ib');
            $this->ranking->createIndex($name, $text, (string)$row['meta']['cfg'], $ranking, !empty($row['meta']['hidden']));
            $this->db->run(
                sprintf('UPDATE "%s" SET meta = meta || ?::jsonb WHERE name = ?', $this->registry()),
                [json_encode(['bm25' => $name]), $newIndex]
            );
        }
        $this->db->run('RESET maintenance_work_mem');
        $this->db->run(sprintf('ANALYZE "%s"', $table));
        $this->db->run(sprintf('ANALYZE "%s"', $text));
        $this->db->run(sprintf('ANALYZE "%s"', $this->part($table, 's')));
        $this->db->run(
            sprintf('UPDATE "%s" SET meta = meta || ?::jsonb WHERE name = ?', $this->registry()),
            [json_encode(['sets' => $shared]), $newIndex]
        );
        if ($oldIndex !== '') {
            $this->db->run(
                sprintf('UPDATE "%s" SET alias = NULL WHERE alias = ? AND name = ?', $this->registry()),
                [$alias, $oldIndex]
            );
        }
        $this->db->run(sprintf('UPDATE "%s" SET alias = ? WHERE name = ?', $this->registry()), [$alias, $newIndex]);
        $this->forget();
    }

    /**
     * In a large mixed catalog nearly every product has a set of its own, and then the way through the sets is longer
     */
    private function hasSharedSets(string $table): bool
    {
        return (bool)$this->db->value(sprintf(
            'SELECT (SELECT count(*) FROM "%s") < (SELECT count(*) FROM "%s") * %F',
            $this->part($table, 's'),
            $table,
            self::MOSTLY_DIFFERENT
        ));
    }

    /**
     * Magento never deletes the index of a store view that was deleted, so its number at the end of the alias is checked
     *
     * @return array<int, array> Store id => the index that is read now, as resolve() returns it
     */
    public function liveIndexes(): array
    {
        if (!$this->hasRegistry()) {
            return [];
        }
        $stores = $this->stores->getStores();
        $live = [];
        foreach ($this->db->rows(
            sprintf('SELECT name, alias FROM "%s" WHERE alias IS NOT NULL ORDER BY created_at, name', $this->registry())
        ) as [$name, $alias]) {
            $storeId = (int)substr((string)strrchr($alias, '_'), 1);
            $index = isset($stores[$storeId]) ? $this->resolve((string)$name) : null;
            if ($index !== null) {
                // After a change of the search engine a store has two for a while, and the later one is right
                $live[$storeId] = $index;
            }
        }
        ksort($live);
        return $live;
    }

    /**
     * @return bool False when there is no such index
     */
    public function putMapping(string $index, array $fields): bool
    {
        $row = $this->row($index);
        if ($row === null) {
            return false;
        }
        $mapping = array_merge($row['mapping'], $fields);
        $searchable = [];
        foreach ($mapping as $field => $definition) {
            if (in_array('_search', (array)($definition['copy_to'] ?? []), true)) {
                $searchable[] = (string)$field;
            }
        }
        $meta = array_merge($row['meta'], $this->searchWeights->assign($searchable));
        $this->db->run(
            sprintf('UPDATE "%s" SET mapping = ?::jsonb, meta = ?::jsonb WHERE name = ?', $this->registry()),
            [json_encode((object)$mapping), json_encode($meta), $index]
        );
        $this->forget();
        return true;
    }

    public function mapping(string $index): array
    {
        return $this->resolve($index)['mapping'] ?? [];
    }

    public function isEmpty(string $index): bool
    {
        $found = $this->resolve($index);
        return $found === null || !$this->db->value(sprintf('SELECT 1 FROM "%s" LIMIT 1', $found['table']));
    }

    /**
     * @return array{name: string, table: string, text: string, sets: string, mapping: array, meta: array}|null The index
     * behind a name or an alias
     */
    public function resolve(string $nameOrAlias): ?array
    {
        if (!array_key_exists($nameOrAlias, $this->resolved)) {
            $this->resolved[$nameOrAlias] = $this->row($nameOrAlias, true);
        }
        return $this->resolved[$nameOrAlias];
    }

    /**
     * @return array<string, array<string, int>> Field => value => number, for the values of layered navigation
     */
    public function dictionary(string $table): array
    {
        if (!isset($this->dictionary[$table])) {
            $this->dictionary[$table] = [];
            foreach ($this->db->rows(sprintf('SELECT id, field, value FROM "%s"', $this->part($table, 'd'))) as $row) {
                $this->dictionary[$table][$row[1]][$row[2]] = (int)$row[0];
            }
        }
        return $this->dictionary[$table];
    }

    /**
     * @return array<string, int> Field to sort or to compare by => the number of its column, see Columns
     */
    public function slots(string $table): array
    {
        if (!isset($this->slots[$table])) {
            $this->slots[$table] = [];
            // A column that another process is only about to add does not count yet
            foreach ($this->db->rows(
                sprintf(
                    'SELECT slot, field FROM "%s" WHERE slot > %d OR EXISTS (SELECT 1 FROM pg_attribute'
                    . " WHERE attrelid = to_regclass(?) AND attname IN ('n' || slot, 's' || slot))",
                    $this->part($table, 'n'),
                    Columns::OWN
                ),
                ['"' . $table . '"']
            ) as $row) {
                $this->slots[$table][$row[1]] = (int)$row[0];
            }
        }
        return $this->slots[$table];
    }

    /**
     * Saves and deletes documents that arrive in the bulk format of OpenSearch: an action, then the document
     */
    public function bulk(array $query): void
    {
        $saves = [];
        $deletes = [];
        $pending = null;
        foreach ($query['body'] ?? [] as $entry) {
            if ($pending !== null) {
                $saves[$pending[0]][$pending[1]] = $entry;
                $pending = null;
                continue;
            }
            $action = (string)array_key_first($entry);
            $index = (string)($entry[$action]['_index'] ?? $query['index'] ?? '');
            $id = $entry[$action]['_id'] ?? null;
            if ($action === 'delete') {
                $deletes[$index][] = (int)$id;
                unset($saves[$index][$id]);
            } else {
                $pending = [$index, $id];
            }
        }
        foreach ($deletes as $index => $ids) {
            $found = $this->resolve((string)$index);
            if ($found !== null) {
                // The words for the admin are under the negative id of the product
                foreach ([$found['table'], $found['text']] as $table) {
                    $this->db->run(
                        sprintf('DELETE FROM "%s" WHERE id = ANY(?::bigint[])', $table),
                        [$this->db->arrayLiteral([...$ids, ...array_map(static fn (int $id) => -$id, $ids)])]
                    );
                }
            }
        }
        foreach ($saves as $index => $documents) {
            $found = $this->resolve((string)$index);
            if ($found !== null && $documents) {
                $this->save($found, $documents);
            }
        }
    }

    private function save(array $index, array $documents): void
    {
        $split = [];
        $pairs = [];
        $numberFields = [];
        $sortFields = [];
        $searched = $index['meta']['search'] ?? true;
        foreach ($documents as $id => $document) {
            $parts = $this->splitter->split($id, (array)$document, $index['mapping'], $index['meta']);
            if (!$searched) {
                $parts['row'] = ['t' => [], 'a' => '', 'b' => '', 'c' => '', 'd' => ''] + $parts['row'];
            }
            $parts['row']['vt'] = empty($index['meta']['vector'])
                ? ''
                : $this->documentText->build((array)$document);
            $split[] = $parts;
            foreach ($parts['facets'] as $pair) {
                $pairs[$pair[0] . '=' . $pair[1]] = $pair;
            }
            $numberFields += $parts['numbers'];
            $sortFields += $parts['sorts'];
        }
        $this->learnValues($index['table'], $pairs);
        $this->learnFields($index['table'], array_keys($numberFields), array_keys($sortFields));
        $numbers = $this->dictionary($index['table']);
        $slots = $this->slots($index['table']);
        $rows = [];
        foreach ($split as $parts) {
            $row = $parts['row'];
            $row['b2'] = empty($index['meta']['body']) ? '' : $this->ranking->body($row, $index['meta']['weights'] ?? []);
            $row['facets'] = [];
            foreach ($parts['facets'] as [$field, $value]) {
                $row['facets'][] = $numbers[$field][$value];
            }
            sort($row['facets']);
            $row += $this->columns($parts['numbers'], $parts['sorts'], $slots);
            $rows[] = $row;
        }
        $rows = $searched ? $this->withSets($index['table'], $rows) : array_map(static fn ($row) => $row + ['fs' => 0], $rows);
        $json = json_encode($rows, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $config = $index['meta']['cfg'] ?? self::DEFAULT_CONFIG;
        // ParadeDB ranks every weight class on its own, so their texts are kept apart
        $ranked = ($index['meta']['ranking'] ?? '') === ParadeDb::NAME ? ParadeDb::COLUMNS : [];
        $vector = [];
        foreach (['a' => 'A', 'b' => 'B', 'c' => 'C', 'd' => 'D'] as $key => $class) {
            $vector[] = sprintf("setweight(to_tsvector('%s'::regconfig, coalesce(r->>'%s', '')), '%s')", $config, $key, $class);
        }
        $this->db->run(
            sprintf(
                'WITH docs AS MATERIALIZED (SELECT r FROM jsonb_array_elements(?::jsonb) AS r),'
                . ' narrow AS (INSERT INTO "%1$s" SELECT p.* FROM docs, jsonb_populate_record(NULL::"%1$s", r) AS p'
                . ' ON CONFLICT (id) DO UPDATE SET %2$s)'
                . ' INSERT INTO "%3$s" (id, terms, strs, fts, body, vtext, vhash%5$s)'
                . " SELECT (r->>'id')::bigint, ARRAY(SELECT jsonb_array_elements_text(r->'t')), r->'s', %4\$s, r->>'b2', NULLIF(r->>'vt', ''), md5(NULLIF(r->>'vt', ''))::uuid%6\$s"
                . ' FROM docs'
                . ' ON CONFLICT (id) DO UPDATE SET terms = EXCLUDED.terms, strs = EXCLUDED.strs, fts = EXCLUDED.fts,'
                . ' body = EXCLUDED.body, vtext = EXCLUDED.vtext, vhash = EXCLUDED.vhash%7$s',
                $index['table'],
                implode(', ', array_map(
                    static fn (string $column) => $column . ' = EXCLUDED.' . $column,
                    $this->columnNames($index['table'])
                )),
                $index['text'],
                implode(' || ', $vector),
                implode('', array_map(static fn (string $column) => ', ' . $column, array_keys($ranked))),
                implode('', array_map(
                    static fn (string $class) => sprintf(", NULLIF(r->>'%s', '')", strtolower($class)),
                    $ranked
                )),
                implode('', array_map(
                    static fn (string $column) => sprintf(', %1$s = EXCLUDED.%1$s', $column),
                    array_keys($ranked)
                ))
            ),
            [str_replace('\u0000', '', (string)$json)]
        );
    }

    /**
     * Magento also indexes products that are out of stock, but only with their SKU when the shop does not show them
     *
     * @param int[] $ids
     * @return int[] Those of the products that customers can find by their words
     */
    public function present(array $index, array $ids): array
    {
        return array_map('intval', array_column($this->db->rows(
            sprintf('SELECT id FROM "%s" WHERE id = ANY(?::bigint[]) AND jsonb_exists(strs, \'name\')', $index['text']),
            [$this->db->arrayLiteral($ids)]
        ), 0));
    }

    /**
     * Saves the words of products that only an admin can find. They are apart from what customers search in, under the
     * negative id of the product
     *
     * @param array<int, string> $texts Product id => words
     */
    public function saveHidden(array $index, array $texts): void
    {
        $this->db->run(
            sprintf(
                'INSERT INTO "%s" (id, terms, strs, fts, hidden)'
                . " SELECT -id, '{}', '{}', to_tsvector(?::regconfig, words), true"
                . ' FROM unnest(?::bigint[], ?::text[]) AS new(id, words)'
                . ' ON CONFLICT (id) DO UPDATE SET fts = EXCLUDED.fts',
                $index['text']
            ),
            [
                $index['meta']['cfg'] ?? self::DEFAULT_CONFIG,
                $this->db->arrayLiteral(array_keys($texts)),
                $this->db->arrayLiteral(array_values($texts)),
            ]
        );
    }

    /**
     * @param array<string, float> $numbers
     * @param array<string, string> $sorts
     * @param array<string, int> $slots
     * @return array<string, mixed> Column => value
     */
    private function columns(array $numbers, array $sorts, array $slots): array
    {
        $columns = $rest = [];
        foreach ($numbers as $field => $value) {
            if ($slots[$field] <= Columns::OWN) {
                $columns['n' . $slots[$field]] = $value;
            } else {
                $rest[$slots[$field] - Columns::OWN] = $value;
            }
        }
        foreach ($sorts as $field => $value) {
            if ($slots[$field] <= Columns::OWN) {
                $columns['s' . $slots[$field]] = $value;
            }
        }
        if ($rest) {
            $columns['vals'] = array_values(array_replace(array_fill(1, max(array_keys($rest)), null), $rest));
        }
        return $columns;
    }

    /**
     * @return string[] Columns of the narrow table that an update of a product replaces
     */
    private function columnNames(string $table): array
    {
        return array_column($this->db->rows(
            'SELECT quote_ident(attname) FROM pg_attribute WHERE attrelid = to_regclass(?) AND attnum > 0'
            . " AND NOT attisdropped AND attname <> 'id'",
            ['"' . $table . '"']
        ), 0);
    }

    /**
     * Gives numbers to the filter values that the index has not seen yet
     *
     * @param array<int|string, array{0: string, 1: string}> $pairs Field and value
     */
    private function learnValues(string $table, array $pairs): void
    {
        $known = $this->dictionary($table);
        $fields = $values = [];
        foreach ($pairs as [$field, $value]) {
            if (!isset($known[$field][$value])) {
                $fields[] = $field;
                $values[] = $value;
            }
        }
        if ($fields) {
            $this->db->run(
                sprintf(
                    'INSERT INTO "%s" (field, value) SELECT * FROM unnest(?::text[], ?::text[]) ON CONFLICT DO NOTHING',
                    $this->part($table, 'd')
                ),
                [$this->db->arrayLiteral($fields), $this->db->arrayLiteral($values)]
            );
            unset($this->dictionary[$table]);
        }
    }

    /**
     * Adds columns for the fields that the index has not seen yet
     *
     * @param string[] $numberFields
     * @param string[] $sortFields
     */
    private function learnFields(string $table, array $numberFields, array $sortFields): void
    {
        $new = array_diff([...$sortFields, ...$numberFields], array_keys($this->slots($table)));
        if (!$new) {
            return;
        }
        // Positions in categories go last: there can be more of them than a table can have columns
        usort($new, static fn ($a, $b) => [str_starts_with((string)$a, 'position_'), $a] <=> [str_starts_with((string)$b, 'position_'), $b]);
        $names = $this->db->arrayLiteral($new);
        $this->db->run(
            sprintf('INSERT INTO "%s" (field) SELECT * FROM unnest(?::text[]) ON CONFLICT DO NOTHING', $this->part($table, 'n')),
            [$names]
        );
        $columns = [];
        foreach ($this->db->rows(
            sprintf('SELECT slot, field FROM "%s" WHERE field = ANY(?::text[]) AND slot <= %d ORDER BY slot', $this->part($table, 'n'), Columns::OWN),
            [$names]
        ) as [$slot, $field]) {
            $columns[] = sprintf(
                'ADD COLUMN IF NOT EXISTS %s%d %s',
                ...(in_array($field, $sortFields, true) ? ['s', $slot, 'text'] : ['n', $slot, 'float8'])
            );
        }
        if ($columns) {
            $this->db->run(sprintf('ALTER TABLE "%s" %s', $table, implode(', ', $columns)));
        }
        unset($this->slots[$table]);
    }

    /**
     * Gives every product the number of its set of filter values
     */
    private function withSets(string $table, array $rows): array
    {
        $sets = [];
        foreach ($rows as $place => $row) {
            $set = '{' . implode(',', $row['facets']) . '}';
            $rows[$place]['fs'] = hash('xxh128', $set);
            $sets[$rows[$place]['fs']] = $set;
        }
        $numbers = $this->setNumbers($table, array_keys($sets));
        $new = array_diff_key($sets, $numbers);
        if ($new) {
            $this->db->run(
                sprintf(
                    'INSERT INTO "%s" (key, facets) SELECT key, facets::int[]'
                    . ' FROM unnest(?::uuid[], ?::text[]) AS new(key, facets) ON CONFLICT DO NOTHING',
                    $this->part($table, 's')
                ),
                [$this->db->arrayLiteral(array_keys($new)), $this->db->arrayLiteral(array_values($new))]
            );
            $numbers += $this->setNumbers($table, array_keys($new));
        }
        foreach ($rows as $place => $row) {
            $rows[$place]['fs'] = $numbers[$row['fs']];
        }
        return $rows;
    }

    /**
     * @param string[] $keys
     * @return array<string, int> Key => number of the set
     */
    private function setNumbers(string $table, array $keys): array
    {
        return array_map('intval', array_column($this->db->rows(
            sprintf(
                "SELECT replace(key::text, '-', ''), fs FROM \"%s\" WHERE key = ANY(?::uuid[])",
                $this->part($table, 's')
            ),
            [$this->db->arrayLiteral($keys)]
        ), 1, 0));
    }

    private function row(string $nameOrAlias, bool $orAlias = false): ?array
    {
        if (!$this->hasRegistry()) {
            return null;
        }
        $sql = sprintf(
            'SELECT name, mapping, meta FROM "%s" WHERE name = ?%s ORDER BY (name = ?) DESC, created_at DESC LIMIT 1',
            $this->registry(),
            $orAlias ? ' OR alias = ?' : ''
        );
        $params = $orAlias ? [$nameOrAlias, $nameOrAlias, $nameOrAlias] : [$nameOrAlias, $nameOrAlias];
        $row = $this->db->rows($sql, $params)[0] ?? null;
        if ($row === null) {
            return null;
        }
        $table = $this->table($row[0]);
        return [
            'name' => $row[0],
            'table' => $table,
            'text' => $this->part($table, 'x'),
            'sets' => $this->part($table, 's'),
            'mapping' => json_decode((string)$row[1], true) ?: [],
            'meta' => json_decode((string)$row[2], true) ?: [],
        ];
    }

    /**
     * Reads everything from the database again at the next request
     */
    public function forget(): void
    {
        $this->resolved = $this->dictionary = $this->slots = [];
    }

    private function registry(): string
    {
        return $this->db->tableName(self::REGISTRY);
    }

    /**
     * Searches ask this instead of creating the table, because a replica cannot create anything
     */
    private function hasRegistry(): bool
    {
        return $this->db->value('SELECT to_regclass(?)', ['"' . $this->registry() . '"']) !== null;
    }

    private function createRegistry(): void
    {
        if (!$this->hasRegistry()) {
            $this->db->run(sprintf(
                'CREATE TABLE IF NOT EXISTS "%s" (name text PRIMARY KEY, alias text, mapping jsonb NOT NULL DEFAULT \'{}\','
                . ' meta jsonb NOT NULL DEFAULT \'{}\', created_at timestamptz NOT NULL DEFAULT now())',
                $this->registry()
            ));
        }
    }

    private function table(string $index): string
    {
        $name = (string)preg_replace('/[^a-z0-9_]/', '_', strtolower($index));
        if (strlen($name) > 40) {
            $name = substr(hash('sha256', $index), 0, 16) . '_' . substr($name, -22);
        }
        return $this->db->tableName(self::PREFIX . $name);
    }

    /**
     * The name of a table or an index that belongs to the main table of a search index
     */
    private function part(string $table, string $suffix): string
    {
        return substr($table, 0, 59) . '_' . $suffix;
    }

    private function textConfig(string $language): string
    {
        $language = strtolower(trim($language));
        if ($language === '' || preg_match('/^[a-z_]+$/', $language) !== 1) {
            return self::DEFAULT_CONFIG;
        }
        $found = $this->db->value('SELECT cfgname FROM pg_ts_config WHERE cfgname = ?', [$language]);
        return $found ? (string)$found : self::DEFAULT_CONFIG;
    }
}
