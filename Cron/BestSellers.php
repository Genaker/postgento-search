<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Cron;

use Genaker\PgSearch\Model\Sales\BestSellers as Sales;

class BestSellers
{
    public function __construct(private readonly Sales $sales)
    {
    }

    public function execute(): void
    {
        if ($this->sales->isEnabled()) {
            $this->sales->refresh();
        }
    }
}
