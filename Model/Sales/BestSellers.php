<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Sales;

use Genaker\PgSearch\Model\Db;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Sales\Model\Order;

/**
 * How much better a product is placed in the sort order "Relevance" because customers buy it. The words stay the main
 * thing: the product with the most orders gets half of its relevance on top, the others less, one without orders nothing.
 */
class BestSellers
{
    private const PATH = 'catalog/search/postgres_best_sellers';
    private const TABLE = 'pgsearch_sales';
    private const DAYS = 90;
    private const MOST = 0.5;

    public function __construct(
        private readonly Db $db,
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $config
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->config->getValue('catalog/search/engine') === 'postgres' && $this->config->isSetFlag(self::PATH);
    }

    /**
     * @return string Table with the columns id and boost, empty when sales do not count or are not collected yet
     */
    public function table(): string
    {
        $name = $this->db->tableName(self::TABLE);
        return $this->isEnabled() && $this->db->value('SELECT to_regclass(?)', ['"' . $name . '"']) !== null ? $name : '';
    }

    /**
     * Reads the orders from the shop's database and saves the result next to the search index
     *
     * @return int Products that were sold
     */
    public function refresh(): int
    {
        $boosts = $this->boosts($this->orders());
        $name = $this->db->tableName(self::TABLE);
        $this->db->run(sprintf('CREATE TABLE IF NOT EXISTS "%s" (id bigint PRIMARY KEY, boost real NOT NULL)', $name));
        $this->db->run(
            sprintf(
                'WITH fresh AS MATERIALIZED (SELECT * FROM unnest(?::bigint[], ?::real[]) AS n(id, boost)),'
                . ' gone AS (DELETE FROM "%1$s" WHERE id NOT IN (SELECT id FROM fresh))'
                . ' INSERT INTO "%1$s" AS t (id, boost) SELECT id, boost FROM fresh ORDER BY id'
                . ' ON CONFLICT (id) DO UPDATE SET boost = excluded.boost WHERE t.boost <> excluded.boost',
                $name
            ),
            [$this->db->arrayLiteral(array_keys($boosts)), $this->db->arrayLiteral($boosts)]
        );
        return count($boosts);
    }

    /**
     * The logarithm keeps one very popular product from making the difference between all others too small to matter
     *
     * @param array<int, int> $orders Product => orders with it
     * @return array<int, float> Product => what its relevance is multiplied by
     */
    public function boosts(array $orders): array
    {
        $most = $orders ? log(1 + max($orders)) : 0;
        return array_map(static fn ($count) => round(1 + self::MOST * log(1 + $count) / $most, 4), $orders);
    }

    /**
     * Orders are counted, not pieces, so one customer who buys a thousand does not make a best seller. A configurable
     * product and the chosen variant are two rows of an order, so both are counted.
     *
     * @return array<int, int>
     */
    private function orders(): array
    {
        $connection = $this->resource->getConnection('sales');
        $select = $connection->select()
            ->from(
                ['item' => $this->resource->getTableName('sales_order_item', 'sales')],
                ['product_id', 'orders' => new Expression('COUNT(DISTINCT item.order_id)')]
            )
            ->join(['o' => $this->resource->getTableName('sales_order', 'sales')], 'o.entity_id = item.order_id', [])
            ->where('o.created_at >= ?', gmdate('Y-m-d H:i:s', time() - self::DAYS * 86400))
            ->where('o.state <> ?', Order::STATE_CANCELED)
            ->where('item.product_id IS NOT NULL')
            ->group('item.product_id');
        return array_map('intval', $connection->fetchPairs($select));
    }
}
