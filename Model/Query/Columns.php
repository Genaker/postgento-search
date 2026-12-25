<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Query;

/**
 * Where the values of a document are kept in the two tables of an index. "h" is the narrow table with the filter
 * values and the numbers, "x" is the table with the text and the strings. A query that needs only "h" does not
 * touch "x", so this object remembers whether anything asked for it.
 */
class Columns
{
    private const NUMBER_TYPES = ['integer', 'long', 'short', 'byte', 'double', 'float', 'half_float', 'scaled_float', 'date'];
    private const MEASURE_TYPES = ['double', 'float', 'date'];

    /**
     * How many fields get columns of their own. A shop can have thousands of categories with a position in each, but
     * Postgres keeps a row within a page of 8 kB, and that is a thousand numbers. An array can be moved out of the page.
     */
    public const OWN = 900;

    private bool $text = false;

    /**
     * @param array<string, int> $slots Field to sort or to compare by => its number
     * @param array $mapping Field types as Magento declared them
     * @param string $sets Table with the different sets of filter values, when products share them
     */
    public function __construct(
        private readonly array $slots,
        private readonly array $mapping,
        private readonly string $sets = ''
    ) {
    }

    public function needsText(): bool
    {
        return $this->text;
    }

    /**
     * "name.keyword" and "name.sort_name" are other forms of the field "name" in OpenSearch; here it is one value
     */
    public function base(string $field): string
    {
        $dot = strpos($field, '.');
        return $dot === false ? $field : substr($field, 0, $dot);
    }

    public function isNumber(string $field): bool
    {
        $field = $this->base($field);
        $type = $this->mapping[$field]['type'] ?? null;
        return isset($this->slots[$field]) && ($type === null || in_array($type, self::NUMBER_TYPES, true));
    }

    /**
     * A price, a weight, a date or a position: it is kept only as a number and never as a filter value
     */
    public function isMeasure(string $field): bool
    {
        $mapping = $this->mapping[$this->base($field)] ?? [];
        $type = $mapping['type'] ?? null;
        return in_array($type, self::MEASURE_TYPES, true)
            || (($mapping['index'] ?? true) === false && in_array($type, self::NUMBER_TYPES, true));
    }

    public function isDate(string $field): bool
    {
        return ($this->mapping[$this->base($field)]['type'] ?? null) === 'date';
    }

    public function number(string $field): string
    {
        $slot = $this->slots[$this->base($field)] ?? null;
        if ($slot === null) {
            return 'NULL::float8';
        }
        return $slot <= self::OWN ? 'h.n' . $slot : sprintf('h.vals[%d]', $slot - self::OWN);
    }

    /**
     * Products that have one of the filter values. When products share their sets of values, it is several times faster
     * to look for the sets first, because there are few of them and a product has only the number of its set.
     *
     * @param int[] $numbers
     */
    public function facet(array $numbers): string
    {
        $condition = sprintf("facets && '{%s}'::int[]", implode(',', $numbers));
        return $this->sets === ''
            ? 'h.' . $condition
            : sprintf('h.fs = ANY(ARRAY(SELECT fs FROM "%s" WHERE %s))', $this->sets, $condition);
    }

    public function string(string $field): string
    {
        $this->text = true;
        return sprintf('x.strs->>%s', $this->quote($this->base($field)));
    }

    /**
     * The value to sort by: a ready key from the narrow table when Magento declared the field as one to sort by
     */
    public function sortString(string $field): string
    {
        $base = $this->base($field);
        foreach (array_keys((array)($this->mapping[$base]['fields'] ?? [])) as $form) {
            if (str_starts_with((string)$form, 'sort_') && ($this->slots[$base] ?? PHP_INT_MAX) <= self::OWN) {
                return sprintf('h.s%d COLLATE "C"', $this->slots[$base]);
            }
        }
        return 'lower(' . $this->string($field) . ')';
    }

    /**
     * A stored text of a document that is already chosen for the page, read from the text table under this name
     */
    public function pageString(string $field, string $alias): string
    {
        return sprintf('%s.strs->>%s', $alias, $this->quote($this->base($field)));
    }

    /**
     * The product id in the text table, where the index over words is
     */
    public function textId(): string
    {
        $this->text = true;
        return 'x.id';
    }

    public function terms(): string
    {
        $this->text = true;
        return 'x.terms';
    }

    public function vector(): string
    {
        $this->text = true;
        return 'x.fts';
    }

    public function quote(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }
}
