<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Cron;

use Genaker\PgSearch\Model\Vector\Settings;
use Genaker\PgSearch\Model\Vector\Vectorizer;

class Vectorize
{
    public function __construct(private readonly Settings $settings, private readonly Vectorizer $vectorizer)
    {
    }

    public function execute(): void
    {
        if ($this->settings->needsVectors() && $this->settings->perRun() > 0) {
            $this->vectorizer->run($this->settings->perRun());
        }
    }
}
