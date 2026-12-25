<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Links;

use Genaker\PgSearch\Model\Links\Chooser;
use Magento\Catalog\Model\Product\Link;
use PHPUnit\Framework\TestCase;

class ChooserTest extends TestCase
{
    private const LIMITS = [Link::LINK_TYPE_RELATED => 2, Link::LINK_TYPE_UPSELL => 1, Link::LINK_TYPE_CROSSSELL => 2];

    public function testEachKindOfLinkHasItsOwnRule(): void
    {
        $chosen = (new Chooser())->choose(
            [
                'price' => 50.0,
                'same' => [[1, 40.0], [2, 500.0], [3, 60.0], [4, 70.0], [5, 50.0]],
                'other' => [[6, 80.0], [7, 10.0], [8, 0.0], [9, 50.0], [10, 5.0]],
            ],
            self::LIMITS
        );
        self::assertSame([3], $chosen[Link::LINK_TYPE_UPSELL], 'the closest one that costs a little more');
        self::assertSame([1, 2], $chosen[Link::LINK_TYPE_RELATED], 'the closest ones, without the up-sell one');
        self::assertSame([7, 9], $chosen[Link::LINK_TYPE_CROSSSELL], 'of another kind, with a price, not more expensive');
    }

    public function testProductWithoutAPriceGetsOnlyRelatedOnes(): void
    {
        $chosen = (new Chooser())->choose(
            ['price' => null, 'same' => [[1, 40.0]], 'other' => [[7, 10.0]]],
            self::LIMITS
        );
        self::assertSame([1], $chosen[Link::LINK_TYPE_RELATED]);
        self::assertSame([], $chosen[Link::LINK_TYPE_UPSELL]);
        self::assertSame([], $chosen[Link::LINK_TYPE_CROSSSELL]);
    }

    public function testZeroSwitchesAKindOff(): void
    {
        $chosen = (new Chooser())->choose(
            ['price' => 50.0, 'same' => [[1, 60.0]], 'other' => []],
            [Link::LINK_TYPE_UPSELL => 0] + self::LIMITS
        );
        self::assertSame([], $chosen[Link::LINK_TYPE_UPSELL]);
        self::assertSame([1], $chosen[Link::LINK_TYPE_RELATED]);
    }
}
