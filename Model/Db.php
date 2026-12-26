<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Config\ConfigOptionsListConstants;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

/**
 * The search tables use Postgres arrays, JSON and full-text types, so the statements go to Postgres as they are
 * written, past the layer that reads Magento's MySQL syntax.
 *
 * Search can live on its own servers. The connection "search" in app/etc/env.php, when it is there, takes the search
 * tables, their indexing and the searches off the main database. Connections named "search_read", "search_read_2" and
 * so on are its replicas: they take the searches, and only the indexing is left on "search".
 */
class Db
{
    private const MAIN = 'default';
    private const SEARCH = 'search';
    private const REPLICA_PREFIX = 'search_read';

    private ?\PDO $pdo = null;

    /**
     * @param bool $reading Whether this object serves searches, which may go to a replica
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly DeploymentConfig $config,
        private readonly LoggerInterface $logger,
        private readonly bool $reading = false
    ) {
    }

    public function pdo(): \PDO
    {
        if ($this->pdo === null) {
            $names = $this->connectionNames();
            $last = array_pop($names);
            foreach ($names as $name) {
                try {
                    return $this->pdo = $this->connect($name);
                } catch (\Exception $e) {
                    // The shop stays open without one replica: the next one answers, and "search" is the last
                    $this->logger->critical($e);
                }
            }
            $this->pdo = $this->connect($last);
        }
        return $this->pdo;
    }

    /**
     * @return string[] Connections to try, in this order. The main database is there only when search has none of its
     * own, so that searches never fall on the shop's database by surprise.
     */
    public function connectionNames(): array
    {
        $configured = (array)$this->config->get(ConfigOptionsListConstants::CONFIG_PATH_DB_CONNECTIONS);
        $names = [];
        if ($this->reading) {
            $names = array_values(array_filter(
                array_map('strval', array_keys($configured)),
                static fn (string $name) => str_starts_with($name, self::REPLICA_PREFIX)
            ));
            shuffle($names);
        }
        $names[] = isset($configured[self::SEARCH]) ? self::SEARCH : self::MAIN;
        return $names;
    }

    /**
     * Whether search has a database of its own, the connection "search"
     */
    public function isSeparate(): bool
    {
        $configured = (array)$this->config->get(ConfigOptionsListConstants::CONFIG_PATH_DB_CONNECTIONS);
        return isset($configured[self::SEARCH]);
    }

    /**
     * Whether searches are read from replicas, the connections "search_read..."
     */
    public function hasReplicas(): bool
    {
        $configured = (array)$this->config->get(ConfigOptionsListConstants::CONFIG_PATH_DB_CONNECTIONS);
        foreach (array_keys($configured) as $name) {
            if (str_starts_with((string)$name, self::REPLICA_PREFIX)) {
                return true;
            }
        }
        return false;
    }

    private function connect(string $name): \PDO
    {
        $pdo = $this->resource->getConnectionByName($name)->getConnection();
        if (!$pdo instanceof \PDO || $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            throw new LocalizedException(
                __('The PostgreSQL search engine needs a PostgreSQL database, and the connection "%1" is not one.', $name)
            );
        }
        return $pdo;
    }

    public function run(string $sql, array $params = []): \PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    /**
     * @return array<int, array<int, mixed>> Rows with numbered columns
     */
    public function rows(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll(\PDO::FETCH_NUM);
    }

    public function value(string $sql, array $params = []): mixed
    {
        return $this->run($sql, $params)->fetchColumn();
    }

    public function tableName(string $name): string
    {
        return $this->resource->getTableName($name);
    }

    /**
     * A Postgres array as one text value, so that a list of any length is one parameter
     */
    public function arrayLiteral(array $values): string
    {
        $items = [];
        foreach ($values as $value) {
            $items[] = '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string)$value) . '"';
        }
        return '{' . implode(',', $items) . '}';
    }
}
