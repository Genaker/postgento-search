<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Query;

use Genaker\PgSearch\Model\Db;
use Genaker\PgSearch\Model\Index\ParadeDb;
use Genaker\PgSearch\Model\Text\Words;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Psr\Log\LoggerInterface;

/**
 * Finds products for a search that found none because of a typo: "swetter" finds sweaters. Only ParadeDB can do it,
 * so this works in an index that is ranked by ParadeDB, see Ranking. Whatever goes wrong here, the search by words
 * has already answered.
 */
class Typos
{
    private const PATH = 'catalog/search/postgres_typos';
    private const LIMIT = 100;
    /** A shorter word has too many neighbours: "red" is one letter from "bed", "rod" and "led" */
    private const ONE_LETTER_FROM = 4;
    private const TWO_LETTERS_FROM = 9;

    public function __construct(
        private readonly Db $db,
        private readonly Words $words,
        private readonly ParadeDb $paradeDb,
        private readonly ScopeConfigInterface $config,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param array{text: string, meta: array} $index
     * @param string $text What the customer typed
     * @param bool $all Whether the search asks for all the words, and not for any of them
     * @return int[] Product ids, the best first; empty when there is nothing to add
     */
    public function find(array $index, string $text, bool $all = false): array
    {
        if (trim($text) === ''
            || ($index['meta']['ranking'] ?? '') !== ParadeDb::NAME
            || empty($index['meta']['bm25'])
            || !$this->config->isSetFlag(self::PATH)
        ) {
            return [];
        }
        $distances = [];
        foreach ($this->words->split($text) as $word) {
            $distances[$word] = $this->distance($word);
        }
        if (!array_filter($distances)) {
            return [];
        }
        try {
            return $this->ask($index, $distances, $all);
        } catch (\Exception $e) {
            $this->logger->error('Search with typos is skipped: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * How many wrong, missing or extra letters the word may have. An article number is found only as it is typed.
     */
    private function distance(string $word): int
    {
        $length = mb_strlen($word);
        if ($length < self::ONE_LETTER_FROM || preg_match('/\d/', $word) === 1) {
            return 0;
        }
        return $length < self::TWO_LETTERS_FROM ? 1 : 2;
    }

    /**
     * @param array<string, int> $distances Word => letters that may differ
     * @return int[]
     */
    private function ask(array $index, array $distances, bool $all): array
    {
        $distances = $this->unknownWords($index, $distances);
        if (!array_filter($distances)) {
            return [];
        }
        $conditions = $params = [];
        foreach ($distances as $word => $distance) {
            $name = ':t' . count($params);
            $params[$name] = (string)$word;
            $conditions[] = $this->paradeDb->match($name, $index['meta']['weights'] ?? [], $distance);
        }
        $rows = $this->db->rows(
            sprintf(
                'SELECT id FROM "%s" WHERE (%s)%s ORDER BY %s DESC LIMIT %d',
                $index['text'],
                implode($all ? ' AND ' : ' OR ', $conditions),
                $this->visible($index),
                $this->paradeDb->score(),
                self::LIMIT
            ),
            $params
        );
        return array_map('intval', array_column($rows, 0));
    }

    /**
     * A word has a typo only when, as it is typed, it is in no product. A word that the index knows is taken as it
     * is: the search found nothing because its products do not have the other words, or a filter has left them out.
     * The words are compared as the search by words compares them.
     *
     * The empty words of the language are left out: "with" and "from" are in every description, and one letter from
     * them are "wish" and "form".
     *
     * @param array<string, int> $distances Word => letters that may differ
     * @return array<string, int> The same without the empty words, and with no letters to differ for a known word
     */
    private function unknownWords(array $index, array $distances): array
    {
        $config = (string)($index['meta']['cfg'] ?? 'simple');
        $rows = $this->db->rows(
            sprintf(
                'SELECT word, (EXISTS (SELECT 1 FROM "%s" WHERE fts @@ to_tsquery(?::regconfig, word)%s))::int AS known'
                . ' FROM unnest(?::text[]) AS word WHERE length(to_tsvector(?::regconfig, word)) > 0',
                $index['text'],
                $this->visible($index)
            ),
            [$config, $this->db->arrayLiteral(array_keys($distances)), $config]
        );
        $checked = [];
        foreach ($rows as [$word, $known]) {
            $checked[(string)$word] = $known ? 0 : $distances[$word];
        }
        return $checked;
    }

    /**
     * Words of products that customers do not see are not known to the shop
     */
    private function visible(array $index): string
    {
        return empty($index['meta']['hidden']) ? '' : ' AND NOT hidden';
    }
}
