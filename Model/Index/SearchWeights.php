<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Index;

use Magento\Framework\App\ResourceConnection;

/**
 * Postgres full-text search knows four weight classes, A to D. The searchable attributes are put into them by their
 * "Search Weight": the highest weight is class A, the next two are B and C, all the rest are D.
 */
class SearchWeights
{
    private const CLASSES = ['A', 'B', 'C'];

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * @param string[] $fields Fields that take part in the search by any word
     * @return array{classes: array<string, string>, weights: array<string, float>}
     */
    public function assign(array $fields): array
    {
        $attributeWeights = $this->attributeWeights();
        $fieldWeights = [];
        foreach ($fields as $field) {
            $code = $attributeWeights[$field] ?? null ? $field : (string)preg_replace('/_value$/', '', $field);
            $fieldWeights[$field] = max(1.0, (float)($attributeWeights[$code] ?? 1));
        }
        $levels = array_values(array_unique($fieldWeights));
        rsort($levels);
        $max = $levels[0] ?? 1.0;
        $classOf = [];
        foreach ($levels as $position => $level) {
            $classOf[(string)$level] = self::CLASSES[$position] ?? 'D';
        }
        $classes = [];
        $weights = ['A' => 1.0, 'B' => 0.4, 'C' => 0.2, 'D' => 0.1];
        $rest = [];
        foreach ($fieldWeights as $field => $weight) {
            $class = $classOf[(string)$weight];
            $classes[$field] = $class;
            if ($class === 'D') {
                $rest[] = $weight / $max;
            } else {
                $weights[$class] = $weight / $max;
            }
        }
        if ($rest) {
            $weights['D'] = array_sum($rest) / count($rest);
        }
        return ['classes' => $classes, 'weights' => $weights];
    }

    /**
     * @return array<string, float> Attribute code => search weight
     */
    private function attributeWeights(): array
    {
        $connection = $this->resource->getConnection();
        $catalog = $this->resource->getTableName('catalog_eav_attribute');
        if (!$connection->isTableExists($catalog)) {
            return [];
        }
        $select = $connection->select()
            ->from(['c' => $catalog], [])
            ->join(['e' => $this->resource->getTableName('eav_attribute')], 'e.attribute_id = c.attribute_id', ['attribute_code'])
            ->columns(['search_weight' => 'c.search_weight'])
            ->where('c.is_searchable = 1');
        return array_map('floatval', $connection->fetchPairs($select));
    }
}
