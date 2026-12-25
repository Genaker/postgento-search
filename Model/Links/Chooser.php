<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Links;

use Magento\Catalog\Model\Product\Link;

/**
 * Decides which of the close products become related, up-sell and cross-sell ones
 */
class Chooser
{
    /** A product three times the price is not an upgrade but another purchase */
    private const MAX_UPGRADE = 2.0;

    /**
     * @param array{price: float|null, same: array, other: array} $found Lists of [product id, price], the closest first
     * @param array<int, int> $limits Link type => how many
     * @return array<int, int[]> Link type => product ids
     */
    public function choose(array $found, array $limits): array
    {
        $price = (float)$found['price'];
        // The same kind of product, but better: a little more expensive
        $upSell = $this->pick(
            $found['same'],
            $limits[Link::LINK_TYPE_UPSELL] ?? 0,
            static fn (float $other) => $price > 0 && $other > $price && $other <= $price * self::MAX_UPGRADE
        );
        // Whatever else is like it, without what is offered as better on the same page
        $related = $this->pick(
            array_filter($found['same'], static fn (array $candidate) => !in_array($candidate[0], $upSell, true)),
            $limits[Link::LINK_TYPE_RELATED] ?? 0,
            static fn () => true
        );
        // In the cart: something of another kind that goes with it and is easy to add
        $crossSell = $this->pick(
            $found['other'],
            $limits[Link::LINK_TYPE_CROSSSELL] ?? 0,
            static fn (float $other) => $other > 0 && $other <= $price
        );
        return [
            Link::LINK_TYPE_RELATED => $related,
            Link::LINK_TYPE_UPSELL => $upSell,
            Link::LINK_TYPE_CROSSSELL => $crossSell,
        ];
    }

    /**
     * @return int[]
     */
    private function pick(array $candidates, int $limit, callable $fits): array
    {
        $picked = [];
        foreach ($candidates as [$id, $price]) {
            if (count($picked) >= $limit) {
                break;
            }
            if ($fits((float)$price)) {
                $picked[] = $id;
            }
        }
        return $picked;
    }
}
