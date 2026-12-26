<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Index;

use Genaker\PgSearch\Model\Text\Words;
use Genaker\PgSearch\Model\Vector\Settings;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\CatalogSearch\Model\Indexer\Fulltext;
use Magento\CatalogSearch\Model\Indexer\Fulltext\Action\DataProvider;
use Magento\Elasticsearch\SearchAdapter\SearchIndexNameResolver;
use Magento\Framework\App\ResourceConnection;

/**
 * Puts the products that customers do not see into the search index, marked as hidden: variants of a configurable
 * product, products that are switched off or not visible. An admin finds them there.
 *
 * Only their words are kept, and only in the table with texts. Prices, filters and numbers of products come from the
 * other table, so a hidden product cannot get into a page of the shop.
 */
class HiddenProducts
{
    private const BATCH = 1000;
    /** Their options are words like "Enabled", which every product has */
    private const WITHOUT_WORDS = ['status', 'visibility', 'tax_class_id'];

    /** @var array<int, array<string, string>> Attribute id => option id => words */
    private array $options = [];

    public function __construct(
        private readonly Store $store,
        private readonly Words $words,
        private readonly DataProvider $dataProvider,
        private readonly SearchIndexNameResolver $names,
        private readonly ResourceConnection $resource,
        private readonly Settings $settings
    ) {
    }

    /**
     * Adds all hidden products to an index that is filled and not in use yet
     */
    public function fill(string $alias, string $index): void
    {
        $storeId = (int)substr((string)strrchr($alias, '_'), 1);
        if ($storeId > 0 && $alias === $this->names->getIndexName($storeId, Fulltext::INDEXER_ID)) {
            $this->add($index, $storeId, null);
        }
    }

    /**
     * Looks at products that have just been indexed: those that customers do not see are not in the index any more
     *
     * @param int[] $ids
     */
    public function update(int $storeId, array $ids): void
    {
        if ($ids && $this->settings->isSearchEngine()) {
            $this->add($this->names->getIndexName($storeId, Fulltext::INDEXER_ID), $storeId, $ids);
        }
    }

    private function add(string $name, int $storeId, ?array $ids): void
    {
        $index = $this->store->resolve($name);
        if ($index === null || empty($index['meta']['hidden'])) {
            return;
        }
        $this->options = [];
        foreach ($this->batches($ids) as $products) {
            $hidden = array_diff_key($products, array_flip($this->store->present($index, array_keys($products))));
            if ($hidden) {
                $this->store->saveHidden($index, $this->texts($storeId, $hidden));
            }
        }
    }

    /**
     * @return iterable<array<int, string>> Product id => SKU
     */
    private function batches(?array $ids): iterable
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName('catalog_product_entity'), ['entity_id', 'sku'])
            ->order('entity_id');
        if ($ids !== null) {
            foreach (array_chunk(array_unique(array_map('intval', $ids)), self::BATCH) as $chunk) {
                yield $connection->fetchPairs((clone $select)->where('entity_id IN (?)', $chunk));
            }
            return;
        }
        $last = 0;
        while ($products = $connection->fetchPairs((clone $select)->where('entity_id > ?', $last)->limit(self::BATCH))) {
            $last = array_key_last($products);
            yield $products;
        }
    }

    /**
     * @param array<int, string> $products
     * @return array<int, string> Product id => all its words
     */
    private function texts(int $storeId, array $products): array
    {
        $attributes = $types = [];
        foreach (['varchar', 'text', 'int'] as $type) {
            foreach ($this->dataProvider->getSearchableAttributes($type) as $id => $attribute) {
                if ($attribute->getIsSearchable() && !in_array($attribute->getAttributeCode(), self::WITHOUT_WORDS, true)) {
                    $attributes[$id] = $attribute;
                    $types[$type][] = $id;
                }
            }
        }
        $values = $types ? $this->dataProvider->getProductAttributes($storeId, array_keys($products), $types) : [];
        $texts = [];
        foreach ($products as $id => $sku) {
            $parts = [$this->words->clean((string)$sku)];
            foreach ($values[$id] ?? [] as $attributeId => $value) {
                if ($value !== null && $value !== '') {
                    $parts[] = $this->text($attributes[$attributeId], $storeId, (string)$value);
                }
            }
            $texts[$id] = trim(implode(' ', $parts));
        }
        return $texts;
    }

    private function text(Attribute $attribute, int $storeId, string $value): string
    {
        if (!in_array($attribute->getFrontendInput(), ['select', 'multiselect'], true)) {
            return $this->words->clean($value);
        }
        $id = (int)$attribute->getId();
        if (!isset($this->options[$id])) {
            $this->options[$id] = [];
            $attribute->setStoreId($storeId);
            foreach ($attribute->usesSource() ? $attribute->getSource()->getAllOptions(false) : [] as $option) {
                if (is_scalar($option['value'] ?? null)) {
                    $this->options[$id][(string)$option['value']] = $this->words->clean((string)$option['label']);
                }
            }
        }
        return implode(' ', array_intersect_key($this->options[$id], array_flip(explode(',', $value))));
    }
}
