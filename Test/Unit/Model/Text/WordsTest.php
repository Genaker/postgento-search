<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Text;

use Genaker\PgSearch\Model\Text\Words;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WordsTest extends TestCase
{
    #[DataProvider('texts')]
    public function testClean(string $text, string $expected): void
    {
        self::assertSame($expected, (new Words())->clean($text));
    }

    public static function texts(): array
    {
        return [
            'tags do not glue words' => ['<p>Warm</p><b>soft</b>', 'Warm soft'],
            'entities' => ['Caf&eacute; &amp; bar', 'Cafe bar'],
            'article number' => ['24-MB01', '24 MB01'],
            'Cyrillic' => ['Тепла, зимова!', 'Тепла зимова'],
            'a letter cut in the middle' => ["Warm \xD1 cap", 'Warm cap'],
            'marks over Latin letters' => ['Crème brûlée, Straße', 'Creme brulee Strasse'],
            'letters of other alphabets stay' => ['Їжак, ґава, йод', 'Їжак ґава йод'],
            'nothing' => ['---', ''],
        ];
    }

    public function testQueryIsSplitTheSameWayAndIsNotEndless(): void
    {
        $words = new Words();
        self::assertSame(['24', 'mb01', 'тепла'], $words->split('24-MB01 "ТЕПЛА"'));
        self::assertSame(['creme'], $words->split('CRÈME'));
        self::assertSame(['creme'], $words->split("cre\u{300}me"));
        self::assertSame([], $words->split(" \"' & | ! "));
        self::assertSame([], $words->split("\xD1"));
        self::assertCount(32, $words->split(str_repeat('word ', 1000)));
    }
}
