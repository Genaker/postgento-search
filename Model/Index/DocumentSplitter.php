<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Index;

use Genaker\PgSearch\Model\Text\SortKey;
use Genaker\PgSearch\Model\Text\Token;
use Genaker\PgSearch\Model\Text\Words;

/**
 * Turns a product document that Magento built for OpenSearch into the columns of the search table: values to filter
 * and count by, numbers to sort and to compare, short strings to sort by, and the text to search in.
 */
class DocumentSplitter
{
    private const TEXT_TYPES = ['text' => true, 'keyword' => true];
    private const FRACTION_TYPES = ['double' => true, 'float' => true];

    public function __construct(
        private readonly Token $token,
        private readonly Words $words,
        private readonly SortKey $sortKey
    ) {
    }

    /**
     * @param array $mapping Field types as Magento declared them for the index
     * @param array $meta Weight classes of the searchable fields and the fields of layered navigation
     * @return array{facets: array<int, array{0: string, 1: string}>, numbers: array<string, float>,
     *     sorts: array<string, string>, row: array}
     */
    public function split(int|string $id, array $document, array $mapping, array $meta): array
    {
        $classes = $meta['classes'] ?? [];
        $facetFields = array_flip($meta['facets'] ?? []);
        $facets = [];
        $terms = [];
        $numbers = [];
        $strings = [];
        $sorts = [];
        $text = ['A' => [], 'B' => [], 'C' => [], 'D' => []];
        foreach ($document as $field => $value) {
            $field = (string)$field;
            $type = $mapping[$field]['type'] ?? null;
            $values = is_array($value) ? $value : [$value];
            if ($type === 'date') {
                $time = $this->token->time(reset($values));
                $numbers += $time === null ? [] : [$field => $time];
                continue;
            }
            $isFacet = isset($facetFields[$field]) && !isset(self::FRACTION_TYPES[$type]);
            // Magento marks what it only shows or sorts by, such as the position in each category. Without these the
            // index over exact values is much smaller.
            $isFilter = ($mapping[$field]['index'] ?? true) !== false;
            // A price is compared and sorted by, never matched exactly
            $isMeasure = $type === null || isset(self::FRACTION_TYPES[$type]);
            foreach ($values as $item) {
                $tokenValue = $this->token->value($item);
                if ($tokenValue === null) {
                    continue;
                }
                if ($isFacet) {
                    $facets[$field . '=' . $tokenValue] = [$field, $tokenValue];
                } elseif ($isFilter && !($isMeasure && $this->token->isNumber($item))) {
                    $terms[$this->token->of($field, $tokenValue)] = true;
                }
            }
            if (isset($classes[$field])) {
                foreach ($values as $item) {
                    if (is_scalar($item) && $item !== '' && !($type === 'keyword' && $this->token->isNumber($item))) {
                        $text[$classes[$field]][] = $this->words->clean((string)$item);
                    }
                }
            }
            if (is_array($value) || $value === null || $value === '') {
                continue;
            }
            if (!$isFacet && $this->token->isNumber($value)) {
                $numbers[$field] = (float)$value;
            }
            if (is_string($value) && ($type === null || isset(self::TEXT_TYPES[$type]))) {
                $strings[$field] = mb_substr($value, 0, Token::MAX_LENGTH);
                if ($this->isSortedBy($mapping[$field] ?? [])) {
                    // Kept beside the numbers, so that sorting a category by name does not read the texts
                    $sorts[$field] = $this->sortKey->of($strings[$field], $meta['locale'] ?? 'root');
                }
            }
        }
        return [
            'facets' => array_values($facets),
            'numbers' => $numbers,
            'sorts' => $sorts,
            'row' => [
                'id' => (int)$id,
                't' => array_map('strval', array_keys($terms)),
                's' => (object)$strings,
                'a' => implode(' ', $text['A']),
                'b' => implode(' ', $text['B']),
                'c' => implode(' ', $text['C']),
                'd' => implode(' ', $text['D']),
            ],
        ];
    }

    /**
     * Magento declares a second form of the field, "sort_<name>", for the attributes a customer can sort by
     */
    public function isSortedBy(array $fieldMapping): bool
    {
        foreach (array_keys((array)($fieldMapping['fields'] ?? [])) as $form) {
            if (str_starts_with((string)$form, 'sort_')) {
                return true;
            }
        }
        return false;
    }
}
