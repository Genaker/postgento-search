<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Text;

use Genaker\PgSearch\Model\Text\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TokenTest extends TestCase
{
    #[DataProvider('values')]
    public function testSameValueIsWrittenOneWay(mixed $value, ?string $expected): void
    {
        self::assertSame($expected, (new Token())->value($value));
    }

    public static function values(): array
    {
        return [
            [5, '5'], ['5', '5'], [5.0, '5'], ['5.00', '5'], ['5.50', '5.5'], [-0.5, '-0.5'], ['100', '100'],
            [true, '1'], [false, '0'],
            'a code, not a number' => ['00123', '00123'],
            'not a number for Postgres' => ['1e5', '1e5'],
            ['red', 'red'], ['', null], [null, null], [['a'], null],
            'a text, not a filter value' => [str_repeat('a', 101), null],
        ];
    }

    public function testDatesAreCompared(): void
    {
        $token = new Token();
        $day = $token->time('2000-10-30');
        self::assertSame(972864000.0, $day);
        self::assertSame($day, $token->time('2000-10-30T00:00:00+00:00'));
        self::assertSame($day, $token->time('2000-10-30T00:00:00Z'));
        self::assertSame($day, $token->time('2000-10-30 02:00:00+02:00'));
        self::assertSame([null, null, null, null], array_map($token->time(...), ['tomorrow', '2000-99-99', '', 5]));
    }

    public function testNumbers(): void
    {
        $token = new Token();
        foreach ([1, 1.5, '0', '-7', '10.25'] as $number) {
            self::assertTrue($token->isNumber($number));
        }
        foreach (['007', '1,5', '1e5', '.5', ' 1', "1\n2", '', null, 'NaN'] as $text) {
            self::assertFalse($token->isNumber($text), var_export($text, true));
        }
    }
}
