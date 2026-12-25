<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Index;

use Magento\Framework\App\ResourceConnection;

/**
 * Fields that layered navigation filters and counts by. Their values are kept as small numbers in the narrow part of
 * the row, because a category page reads them for every product of the category.
 */
class FacetFields
{
    private const ALWAYS = ['category_ids', 'visibility'];

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * @return string[]
     */
    public function list(): array
    {
        $connection = $this->resource->getConnection();
        $catalog = $this->resource->getTableName('catalog_eav_attribute');
        if (!$connection->isTableExists($catalog)) {
            return self::ALWAYS;
        }
        $select = $connection->select()
            ->from(['c' => $catalog], [])
            ->join(['e' => $this->resource->getTableName('eav_attribute')], 'e.attribute_id = c.attribute_id', ['attribute_code'])
            ->where('c.is_filterable > 0 OR c.is_filterable_in_search > 0');
        return array_values(array_unique(array_merge(self::ALWAYS, $connection->fetchCol($select))));
    }
}
