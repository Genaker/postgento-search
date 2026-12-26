<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model;

use Magento\AdvancedSearch\Model\Client\ClientInterface;
use Magento\Elasticsearch\Model\Adapter\FieldsMappingPreprocessorInterface;
use Genaker\PgSearch\Model\Index\HiddenProducts;
use Genaker\PgSearch\Model\Index\Store;
use Genaker\PgSearch\Model\Query\Executor;
use OpenSearch\Common\Exceptions\Missing404Exception;

/**
 * Stands where Magento expects an OpenSearch client and has the same methods, but the documents live in Postgres
 * tables and the searches are SQL queries. Magento's own code for OpenSearch builds the documents and the requests.
 */
class Client implements ClientInterface
{
    /**
     * @param array $options Host, port and the like for OpenSearch; nothing here is needed for the database
     * @param FieldsMappingPreprocessorInterface[] $fieldsMappingPreprocessors The same ones Magento runs for
     * OpenSearch; one of them marks the fields that a search by any word looks into
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function __construct(
        private readonly Store $store,
        private readonly Executor $executor,
        private readonly HiddenProducts $hidden,
        array $options = [],
        private readonly array $fieldsMappingPreprocessors = []
    ) {
    }

    public function ping(): bool
    {
        return $this->store->isAvailable();
    }

    public function testConnection(): bool
    {
        return $this->store->isAvailable();
    }

    /**
     * @return array The answer of a bulk request in which nothing failed: a failure here is an exception
     */
    public function bulkQuery(array $query): array
    {
        $this->store->bulk($query);
        $this->executor->forget();
        return ['errors' => false, 'items' => []];
    }

    public function createIndex(string $index, array $settings): void
    {
        $this->store->create($index, $settings);
        $this->executor->forget();
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function putIndexSettings(string $index, array $settings): void
    {
    }

    public function deleteIndex(string $index): void
    {
        $this->store->drop($index);
        $this->executor->forget();
    }

    public function isEmptyIndex(string $index): bool
    {
        return $this->store->isEmpty($index);
    }

    public function updateAlias(string $alias, string $newIndex, string $oldIndex = ''): void
    {
        $this->hidden->fill($alias, $newIndex);
        $this->store->moveAlias($alias, $newIndex, $oldIndex);
        $this->executor->forget();
    }

    public function indexExists(string $index): bool
    {
        return $this->store->exists($index);
    }

    public function existsAlias(string $alias, string $index = ''): bool
    {
        $indexes = $this->store->aliasIndexes($alias);
        return $index === '' ? (bool)$indexes : in_array($index, $indexes, true);
    }

    public function getAlias(string $alias): array
    {
        return array_fill_keys($this->store->aliasIndexes($alias), ['aliases' => [$alias => []]]);
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function addFieldsMapping(array $fields, string $index, string $entityType): void
    {
        foreach ($this->fieldsMappingPreprocessors as $preprocessor) {
            $fields = $preprocessor->process($fields);
        }
        if (!$this->store->putMapping($index, $fields)) {
            // Magento catches exactly this, looks up the index that a reindex has just put in place, and tries again
            throw new Missing404Exception(sprintf('There is no search index "%s".', $index));
        }
        $this->executor->forget();
    }

    public function getMapping(array $params): array
    {
        $index = (string)($params['index'] ?? '');
        return [$index => ['mappings' => ['properties' => $this->store->mapping($index)]]];
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function deleteMapping(string $index, string $entityType): void
    {
    }

    public function query(array $query): array
    {
        return $this->executor->search($query);
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function suggest(array $query): array
    {
        return [];
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function openPointInTime(array $params = []): array
    {
        return ['pit_id' => 'postgres'];
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function closePointInTime(array $params = []): array
    {
        return ['succeeded' => true];
    }
}
