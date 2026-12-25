<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Text;

use Genaker\PgSearch\Model\Text\SortKey;
use PHPUnit\Framework\TestCase;

class SortKeyTest extends TestCase
{
    public function testBytesOfKeysStandInTheOrderOfTheAlphabet(): void
    {
        $names = ['24-MB01', 'гора', 'ґанок', 'дим', 'єнот', 'ікра', 'їжак', 'йод', 'яблуко', 'apple', 'Éclair', 'eclairs', 'Zebra'];
        $mixed = array_reverse($names);
        $key = new SortKey();
        usort($mixed, static fn (string $a, string $b) => strcmp($key->of($a, 'uk_UA'), $key->of($b, 'uk_UA')));
        self::assertSame($names, $mixed);
    }

    public function testCaseDoesNotMatterAndMarksDo(): void
    {
        $key = new SortKey();
        self::assertSame($key->of('BAG'), $key->of('bag'));
        self::assertNotSame($key->of('Éclair'), $key->of('eclair'));
    }

    public function testKeyIsAValidTextForPostgres(): void
    {
        foreach (['', 'T-Shirt', "a\0b", 'крем-брюле', "broken \xC3"] as $text) {
            $key = (new SortKey())->of($text);
            self::assertTrue(mb_check_encoding($key, 'UTF-8'));
            self::assertStringNotContainsString("\0", $key);
        }
    }
}
