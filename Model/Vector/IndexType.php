<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Vector;

use Magento\Framework\Data\OptionSourceInterface;

class IndexType implements OptionSourceInterface
{
    public const COMPACT = 'compact';
    public const PRECISE = 'precise';

    public function toOptionArray(): array
    {
        return [
            ['value' => self::COMPACT, 'label' => __('Compact: about 5 times smaller')],
            ['value' => self::PRECISE, 'label' => __('Precise: larger and faster')],
        ];
    }
}
