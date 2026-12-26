<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Index;

use Magento\Framework\Data\OptionSourceInterface;

class RankingOptions implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => Ranking::AUTO, 'label' => __('Automatic: the best that the search database has')],
            ['value' => ParadeDb::NAME, 'label' => __('ParadeDB: fields ranked apart by their search weight, typos forgiven')],
            ['value' => Ranking::TEXTSEARCH, 'label' => __('BM25 of pg_textsearch')],
            ['value' => Ranking::BUILT_IN, 'label' => __('Built into PostgreSQL')],
        ];
    }
}
