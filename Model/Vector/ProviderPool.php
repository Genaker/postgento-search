<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Vector;

use Genaker\PgSearch\Api\EmbeddingProviderInterface;
use Magento\Framework\Data\OptionSourceInterface;
use Magento\Framework\Exception\LocalizedException;

class ProviderPool implements OptionSourceInterface
{
    /**
     * @param EmbeddingProviderInterface[] $providers Code => service
     */
    public function __construct(private readonly array $providers = [])
    {
    }

    public function get(string $code): EmbeddingProviderInterface
    {
        return $this->providers[$code]
            ?? throw new LocalizedException(__('There is no AI service "%1" for vector search.', $code));
    }

    public function toOptionArray(): array
    {
        $options = [];
        foreach ($this->providers as $code => $provider) {
            $options[] = ['value' => $code, 'label' => $provider->label()];
        }
        return $options;
    }
}
