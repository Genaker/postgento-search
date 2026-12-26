<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Plugin;

use Genaker\PgSearch\Model\Admin\ProductSearch;
use Magento\CatalogSearch\Ui\DataProvider\Product\AddFulltextFilterToCollection;
use Magento\Framework\Data\Collection;

/**
 * The search box above the grid of products, and the same box where an admin picks related products
 */
class AdminSearch
{
    public function __construct(private readonly ProductSearch $search)
    {
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundAddFilter(
        AddFulltextFilterToCollection $subject,
        callable $proceed,
        Collection $collection,
        $field,
        $condition = null
    ): void {
        $ids = $this->search->find((string)($condition['fulltext'] ?? ''));
        if ($ids === null) {
            $proceed($collection, $field, $condition);
            return;
        }
        // As Magento does: without any product the list has to be empty and not whole
        $collection->addIdFilter($ids ?: -1);
    }
}
