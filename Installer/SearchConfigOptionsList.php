<?php

declare(strict_types=1);

namespace Genaker\PgSearch\Installer;

use Magento\Setup\Model\SearchConfigOptionsList as MagentoOptions;

/**
 * Offers the search in PostgreSQL in bin/magento setup:install --search-engine.
 */
class SearchConfigOptionsList extends MagentoOptions
{
    /**
     * @inheritdoc
     */
    public function getAvailableSearchEngineList(): array
    {
        return parent::getAvailableSearchEngineList() + ['postgres' => 'PostgreSQL'];
    }
}
