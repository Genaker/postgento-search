<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Indexer;

use Genaker\PgSearch\Model\Links\Generator;
use Genaker\PgSearch\Model\Vector\Settings;
use Magento\Framework\Indexer\ActionInterface;
use Magento\Framework\Mview\ActionInterface as MviewActionInterface;

/**
 * Related, up-sell and cross-sell products from vectors, as an indexer of Magento: "indexer:reindex" runs it, and cron
 * runs it when new vectors have made it invalid. When it is switched off in the configuration it does nothing.
 */
class ProductLinks implements ActionInterface, MviewActionInterface
{
    public const ID = 'genaker_search_product_links';

    public function __construct(private readonly Generator $generator, private readonly Settings $settings)
    {
    }

    public function executeFull()
    {
        if ($this->settings->isLinksEnabled()) {
            $this->generator->run();
        }
    }

    public function executeList(array $ids)
    {
        if ($ids && $this->settings->isLinksEnabled()) {
            $this->generator->run(array_map('intval', $ids));
        }
    }

    /**
     * @param int[] $ids Products from the change log
     */
    public function execute($ids)
    {
        $this->executeList((array)$ids);
    }

    public function executeRow($id)
    {
        $this->executeList([$id]);
    }
}
