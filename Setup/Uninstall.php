<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Setup;

use Genaker\PgSearch\Model\Removal;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\UninstallInterface;

/**
 * Runs with bin/magento module:uninstall Genaker_PgSearch --remove-data, for a module installed by Composer
 */
class Uninstall implements UninstallInterface
{
    public function __construct(private readonly Removal $removal)
    {
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function uninstall(SchemaSetupInterface $setup, ModuleContextInterface $context): void
    {
        $this->removal->run('opensearch');
    }
}
