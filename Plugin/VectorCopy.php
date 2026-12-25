<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Plugin;

use Genaker\PgSearch\Model\Client;
use Genaker\PgSearch\Model\Index\Store;
use Genaker\PgSearch\Model\Vector\Settings;
use Magento\AdvancedSearch\Model\Client\ClientInterface;

/**
 * Vectors of products do not depend on the search engine. When OpenSearch does the searching, this repeats what Magento
 * writes to it in Postgres: only the texts and the filter values that vectors, product links and other modules need.
 */
class VectorCopy
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Client $copy,
        private readonly Store $store
    ) {
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterCreateIndex(ClientInterface $subject, mixed $result, string $index, array $settings): mixed
    {
        if ($this->settings->needsVectors()) {
            // An index with this name can be left from the time when Postgres was the search engine
            $this->copy->deleteIndex($index);
            $this->copy->createIndex($index, $settings);
        }
        return $result;
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterAddFieldsMapping(
        ClientInterface $subject,
        mixed $result,
        array $fields,
        string $index,
        string $entityType
    ): mixed {
        if ($this->hasCopy($index)) {
            $this->copy->addFieldsMapping($fields, $index, $entityType);
        }
        return $result;
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterBulkQuery(ClientInterface $subject, mixed $result, array $query): mixed
    {
        if ($this->settings->needsVectors()) {
            $this->copy->bulkQuery($query);
        }
        return $result;
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterUpdateAlias(ClientInterface $subject, mixed $result, string $alias, string $newIndex): mixed
    {
        if ($this->hasCopy($newIndex)) {
            $old = array_diff($this->store->aliasIndexes($alias), [$newIndex]);
            $this->copy->updateAlias($alias, $newIndex);
            array_map($this->copy->deleteIndex(...), $old);
        }
        return $result;
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterDeleteIndex(ClientInterface $subject, mixed $result, string $index): mixed
    {
        if ($this->hasCopy($index)) {
            $this->copy->deleteIndex($index);
        }
        return $result;
    }

    private function hasCopy(string $index): bool
    {
        return $this->settings->needsVectors() && $this->store->exists($index);
    }
}
