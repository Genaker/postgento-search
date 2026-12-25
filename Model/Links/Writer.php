<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Links;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * Saves the chosen products as ordinary product links of Magento, so pages, the cart, the API and the admin panel show
 * them with no changes. A table of its own remembers which links were generated: links that people made stay as they are.
 */
class Writer
{
    /** Generated links stand after the ones people put in order */
    private const FIRST_POSITION = 1000;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * @param array<int, array<int, int[]>> $chosen Product => link type => linked products
     * @param array<int, int> $limits Link type => how many links a product has at most, made by people or generated
     * @return int[] Products whose links have changed
     */
    public function save(array $chosen, array $limits): array
    {
        if (!$chosen) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $existing = $this->existing($connection, array_keys($chosen));
        $known = $this->knownProducts($connection, $chosen);
        $remove = $insert = $changed = [];
        foreach ($chosen as $product => $types) {
            foreach ($types as $type => $linked) {
                $manual = $existing[$product][$type]['manual'] ?? [];
                $generated = $existing[$product][$type]['generated'] ?? [];
                $wanted = array_slice(
                    array_values(array_filter($linked, static fn (int $id) => isset($known[$id]) && !in_array($id, $manual, true))),
                    0,
                    max(0, ($limits[$type] ?? 0) - count($manual))
                );
                if ($wanted === array_values($generated)) {
                    continue;
                }
                $changed[$product] = $product;
                array_push($remove, ...array_keys($generated));
                foreach ($wanted as $place => $id) {
                    $insert[$product . '-' . $type . '-' . $id] = [$product, $id, $type, self::FIRST_POSITION + $place];
                }
            }
        }
        if ($changed) {
            $connection->beginTransaction();
            try {
                $this->replace($connection, $remove, $insert);
                $connection->commit();
            } catch (\Throwable $e) {
                $connection->rollBack();
                throw $e;
            }
        }
        return array_values($changed);
    }

    /**
     * Removes every generated link and leaves the ones people made
     */
    public function clear(): int
    {
        $connection = $this->resource->getConnection();
        $generated = $connection->select()->from($this->table('genaker_search_product_link'), ['link_id']);
        return $connection->delete($this->table('catalog_product_link'), ['link_id IN (?)' => $generated]);
    }

    private function replace(AdapterInterface $connection, array $remove, array $insert): void
    {
        $links = $this->table('catalog_product_link');
        if ($remove) {
            $connection->delete($links, ['link_id IN (?)' => $remove]);
        }
        if (!$insert) {
            return;
        }
        $connection->insertArray(
            $links,
            ['product_id', 'linked_product_id', 'link_type_id'],
            array_map(static fn (array $row) => array_slice($row, 0, 3), array_values($insert))
        );
        $positionAttributes = $connection->fetchPairs(
            $connection->select()
                ->from($this->table('catalog_product_link_attribute'), ['link_type_id', 'product_link_attribute_id'])
                ->where('product_link_attribute_code = ?', 'position')
        );
        $saved = $connection->fetchAll(
            $connection->select()
                ->from($links, ['link_id', 'product_id', 'linked_product_id', 'link_type_id'])
                ->where('product_id IN (?)', array_unique(array_column($insert, 0)))
        );
        $positions = $generated = [];
        foreach ($saved as $link) {
            $row = $insert[$link['product_id'] . '-' . $link['link_type_id'] . '-' . $link['linked_product_id']] ?? null;
            if ($row !== null) {
                $generated[] = [(int)$link['link_id']];
                $positions[] = [(int)$positionAttributes[$link['link_type_id']], (int)$link['link_id'], $row[3]];
            }
        }
        $connection->insertArray($this->table('genaker_search_product_link'), ['link_id'], $generated);
        $connection->insertArray(
            $this->table('catalog_product_link_attribute_int'),
            ['product_link_attribute_id', 'link_id', 'value'],
            $positions
        );
    }

    /**
     * @param int[] $products
     * @return array<int, array<int, array{manual?: int[], generated?: int[]}>> Product => type => link id => linked product
     */
    private function existing(AdapterInterface $connection, array $products): array
    {
        $select = $connection->select()
            ->from(['l' => $this->table('catalog_product_link')], ['link_id', 'product_id', 'linked_product_id', 'link_type_id'])
            ->joinLeft(['g' => $this->table('genaker_search_product_link')], 'g.link_id = l.link_id', ['generated' => 'g.link_id'])
            ->joinLeft(
                ['a' => $this->table('catalog_product_link_attribute')],
                'a.link_type_id = l.link_type_id AND a.product_link_attribute_code = \'position\'',
                []
            )
            ->joinLeft(
                ['p' => $this->table('catalog_product_link_attribute_int')],
                'p.link_id = l.link_id AND p.product_link_attribute_id = a.product_link_attribute_id',
                []
            )
            ->where('l.product_id IN (?)', $products)
            ->order(['p.value', 'l.link_id']);
        $existing = [];
        foreach ($connection->fetchAll($select) as $row) {
            $kind = $row['generated'] === null ? 'manual' : 'generated';
            $existing[(int)$row['product_id']][(int)$row['link_type_id']][$kind][(int)$row['link_id']]
                = (int)$row['linked_product_id'];
        }
        return $existing;
    }

    /**
     * The search index can still have a product that was deleted a moment ago
     *
     * @return array<int, true>
     */
    private function knownProducts(AdapterInterface $connection, array $chosen): array
    {
        $ids = array_keys($chosen);
        foreach ($chosen as $types) {
            array_push($ids, ...array_merge(...array_values($types)));
        }
        $select = $connection->select()
            ->from($this->table('catalog_product_entity'), ['entity_id'])
            ->where('entity_id IN (?)', array_values(array_unique($ids)));
        return array_fill_keys(array_map('intval', $connection->fetchCol($select)), true);
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }
}
