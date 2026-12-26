<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Index;

/**
 * The SQL of ParadeDB (the pg_search extension). It ranks the fields of each search weight on their own and forgives typos,
 * which the full-text search of Postgres and pg_textsearch do not do.
 *
 * It is used only in an index that is ranked by ParadeDB, see Ranking: that needs a search database of its own, the
 * connection "search". The database of the shop is never asked to have this extension.
 */
class ParadeDb
{
    public const NAME = 'paradedb';
    public const EXTENSION = 'pg_search';
    /** The index type "paradedb" and the pdb.* types of this class appeared in this version */
    public const MINIMUM = '0.25.0';

    /** Column of the text table => weight class of the fields in it */
    public const COLUMNS = ['ta' => 'A', 'tb' => 'B', 'tc' => 'C', 'td' => 'D'];

    private const WEIGHTS = ['A' => 1.0, 'B' => 0.4, 'C' => 0.2, 'D' => 0.1];
    private const LEAST_WEIGHT = 0.01;
    /** Before this version an index has to name its key; from it on the option is deprecated and ignored */
    private const KEY_FIELD_UNTIL = '0.26.0';
    private const STEMMERS = [
        'arabic', 'czech', 'danish', 'dutch', 'english', 'finnish', 'french', 'german', 'greek', 'hungarian', 'italian',
        'norwegian', 'polish', 'portuguese', 'romanian', 'russian', 'spanish', 'swedish', 'tamil', 'turkish',
    ];
    private const STOP_WORDS = [
        'czech', 'danish', 'dutch', 'english', 'finnish', 'french', 'german', 'hungarian', 'italian', 'norwegian',
        'polish', 'portuguese', 'russian', 'spanish', 'swedish',
    ];

    /**
     * @param string $config Text search configuration of Postgres, which is the name of a language or "simple"
     * @param string $version Version of the pg_search extension
     */
    public function indexSql(string $name, string $table, string $config, string $version): string
    {
        $options = [];
        if (in_array($config, self::STEMMERS, true)) {
            $options[] = "'stemmer=" . $config . "'";
        }
        if (in_array($config, self::STOP_WORDS, true)) {
            $options[] = "'stopwords_language=" . $config . "'";
        }
        $tokenizer = 'pdb.simple' . ($options ? '(' . implode(', ', $options) . ')' : '');
        $columns = ['id'];
        foreach (array_keys(self::COLUMNS) as $column) {
            $columns[] = sprintf('(%s::%s)', $column, $tokenizer);
        }
        return sprintf(
            'CREATE INDEX IF NOT EXISTS "%s" ON "%s" USING paradedb (%s)%s',
            $name,
            $table,
            implode(', ', $columns),
            version_compare($version, self::KEY_FIELD_UNTIL, '<') ? " WITH (key_field = 'id')" : ''
        );
    }

    /**
     * A condition that finds the documents with any of the words in any field. A more important field adds more to
     * the score of the document.
     *
     * @param string $parameter Name of the parameter that holds the words, with its colon
     * @param array<string, float> $weights Weight class => weight, the greatest is 1
     * @param int $typos How many wrong, missing or extra letters a word may have: 0, 1 or 2
     */
    public function match(string $parameter, array $weights, int $typos = 0): string
    {
        // In parentheses, so that conditions of several words can be joined with AND as well
        $weights += self::WEIGHTS;
        $conditions = [];
        foreach (self::COLUMNS as $column => $class) {
            $conditions[] = sprintf(
                '%s ||| %s::text%s::pdb.boost(%F)',
                $column,
                $parameter,
                $typos > 0 ? sprintf('::pdb.fuzzy(%d)', min(2, $typos)) : '',
                max(self::LEAST_WEIGHT, (float)$weights[$class])
            );
        }
        return '(' . implode(' OR ', $conditions) . ')';
    }

    /**
     * The best documents first
     */
    public function score(): string
    {
        return 'pdb.score(id)';
    }
}
