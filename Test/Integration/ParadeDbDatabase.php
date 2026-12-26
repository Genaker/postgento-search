<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Integration;

use Genaker\PgSearch\Model\Db;
use Genaker\PgSearch\Model\Index\ParadeDb;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManager\ObjectManager;
use Magento\TestFramework\Helper\Bootstrap;

/**
 * Gives a test a search database of its own that has ParadeDB, with PostgreSQL as the search engine of the shop.
 *
 * The database is the connection "search" of the test shop, or the one that these variables of the environment name:
 * PGSEARCH_PARADEDB_HOST (with the port), PGSEARCH_PARADEDB_NAME, PGSEARCH_PARADEDB_USER, PGSEARCH_PARADEDB_PASSWORD.
 * Without either the test is skipped.
 *
 * Magento does not let a test change app/etc/env.php, so the connection comes from the variable MAGENTO_DC__OVERRIDE,
 * which Magento reads as more deployment configuration; the files of the test shop stay as they are.
 */
trait ParadeDbDatabase
{
    private bool $paradeDbConnected = false;
    private bool $paradeDbReplica = false;

    private function enterParadeDb(): void
    {
        $objects = Bootstrap::getObjectManager();
        $deployment = $objects->get(DeploymentConfig::class);
        if (!$deployment->get('db/connection/search')) {
            $host = (string)getenv('PGSEARCH_PARADEDB_HOST');
            if ($host === '') {
                self::markTestSkipped('No search database with ParadeDB: set PGSEARCH_PARADEDB_HOST.');
            }
            $db = $deployment->getConfigData('db');
            $db['connection']['search'] = [
                'host' => $host,
                'dbname' => (string)(getenv('PGSEARCH_PARADEDB_NAME') ?: 'search'),
                'username' => (string)(getenv('PGSEARCH_PARADEDB_USER') ?: 'magento'),
                'password' => (string)(getenv('PGSEARCH_PARADEDB_PASSWORD') ?: 'magento'),
            ] + $db['connection']['default'];
            putenv('MAGENTO_DC__OVERRIDE=' . json_encode(['db' => $db]));
            $this->rereadDeployment();
            $this->paradeDbConnected = true;
        }
        $this->forgetObjects();
        // The test shop may have been installed with another search engine
        $objects->get(MutableScopeConfigInterface::class)->setValue('catalog/search/engine', 'postgres');
        if (!$this->db()->value('SELECT 1 FROM pg_extension WHERE extname = ?', [ParadeDb::EXTENSION])) {
            $this->leaveParadeDb();
            self::markTestSkipped('The search database has no ParadeDB: CREATE EXTENSION pg_search.');
        }
    }

    /**
     * Searches are then read from the connection "search_read", which is the same database under another name
     */
    private function addSearchReplica(): void
    {
        $db = Bootstrap::getObjectManager()->get(DeploymentConfig::class)->getConfigData('db');
        $db['connection']['search_read'] = $db['connection']['search'];
        putenv('MAGENTO_DC__OVERRIDE=' . json_encode(['db' => $db]));
        $this->rereadDeployment();
        $this->paradeDbReplica = true;
        $this->forgetObjects();
    }

    private function leaveParadeDb(): void
    {
        $objects = Bootstrap::getObjectManager();
        $objects->get(MutableScopeConfigInterface::class)->clean();
        if ($this->paradeDbReplica) {
            $this->closeSearchConnection('search_read');
        }
        if ($this->paradeDbConnected) {
            $this->closeSearchConnection('search');
        }
        if ($this->paradeDbConnected || $this->paradeDbReplica) {
            putenv('MAGENTO_DC__OVERRIDE');
            $this->rereadDeployment();
            $this->paradeDbConnected = $this->paradeDbReplica = false;
        }
        $this->forgetObjects();
    }

    /**
     * ResourceConnection::closeConnection() takes the name of a resource, and for a name it does not know it closes
     * the connection of the shop, in the middle of the test framework's work. So the connection is closed by itself.
     */
    private function closeSearchConnection(string $name): void
    {
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $property = new \ReflectionProperty(ResourceConnection::class, 'connections');
        $connections = $property->getValue($resource);
        if (isset($connections[$name])) {
            $connections[$name]->closeConnection();
            unset($connections[$name]);
            $property->setValue($resource, $connections);
        }
    }

    /**
     * The test framework keeps the resource connection between tests, with the deployment configuration
     * it was made with, so that one has to read the variable again as well.
     */
    private function rereadDeployment(): void
    {
        $objects = Bootstrap::getObjectManager();
        $resource = $objects->get(ResourceConnection::class);
        $kept = (new \ReflectionProperty(ResourceConnection::class, 'deploymentConfig'))->getValue($resource);
        $kept->resetData();
        $objects->get(DeploymentConfig::class)->resetData();
    }

    /**
     * Objects of this module that were made earlier keep the database and the ranking they began with.
     * Magento's own search objects keep the engine they began with: a test that goes through them forgets those too.
     */
    private function forgetObjects(bool $magentoToo = false): void
    {
        $objects = Bootstrap::getObjectManager();
        $made = (new \ReflectionProperty(ObjectManager::class, '_sharedInstances'))->getValue($objects);
        $pattern = $magentoToo
            ? '/^(Genaker\\\\PgSearch|Magento\\\\(Elasticsearch\d*|OpenSearch|AdvancedSearch|CatalogSearch|Search|Framework\\\\Search|Framework\\\\Api))\\\\'
                . '|elasticsearch|opensearch/i'
            : '/^Genaker\\\\PgSearch\\\\/';
        foreach (array_keys($made) as $name) {
            if (preg_match($pattern, ltrim($name, '\\'))) {
                $objects->removeSharedInstance($name);
            }
        }
    }

    private function db(): Db
    {
        return Bootstrap::getObjectManager()->get(Db::class);
    }
}
