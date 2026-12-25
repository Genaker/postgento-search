<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Vector;

use Genaker\PgSearch\Model\Vector\DocumentText;
use Genaker\PgSearch\Model\Vector\Settings;
use PHPUnit\Framework\TestCase;

class DocumentTextTest extends TestCase
{
    private function text(int $length = 1000): DocumentText
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('textLength')->willReturn($length);
        return new DocumentText($settings);
    }

    public function testTellsWhatTheProductIsWithoutCodesAndPrices(): void
    {
        $text = $this->text()->build(
            [
                'name' => "Yoga Jacket\nYoga Jacket-XS-Blue",
                'description' => '<p>Warm &amp; soft</p>',
                'sku' => 'WJ01',
                'price' => 10,
            ]
        );
        self::assertSame('Yoga Jacket. Warm & soft', $text);
    }

    public function testLongDescriptionIsCut(): void
    {
        self::assertSame(1000, mb_strlen($this->text()->build(['name' => 'a', 'description' => str_repeat('щ', 5000)])));
    }

    public function testCutsBetweenWords(): void
    {
        $product = ['name' => 'Тепла зимова куртка з капюшоном'];
        self::assertSame('Тепла зимова куртка', $this->text(20)->build($product));
        self::assertSame('Тепла зимова куртка', $this->text(19)->build($product));
    }

    public function testZeroSendsEverything(): void
    {
        self::assertSame(5003, mb_strlen($this->text(0)->build(['name' => 'a', 'description' => str_repeat('щ', 5000)])));
    }
}
