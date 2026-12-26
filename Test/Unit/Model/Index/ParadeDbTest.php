<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Index;

use Genaker\PgSearch\Model\Index\ParadeDb;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ParadeDbTest extends TestCase
{
    #[DataProvider('indexes')]
    public function testIndexFollowsTheLanguageAndTheVersion(string $config, string $version, string $tokenizer, string $end): void
    {
        $sql = (new ParadeDb())->indexSql('i', 't', $config, $version);
        self::assertSame(
            sprintf(
                'CREATE INDEX IF NOT EXISTS "i" ON "t" USING paradedb (id, (ta::%1$s), (tb::%1$s), (tc::%1$s), (td::%1$s))%2$s',
                $tokenizer,
                $end
            ),
            $sql
        );
    }

    public static function indexes(): array
    {
        return [
            'words of a language lose their endings and its empty words' => [
                'english', '0.28.4', "pdb.simple('stemmer=english', 'stopwords_language=english')", '',
            ],
            'a language with endings only' => ['turkish', '0.28.4', "pdb.simple('stemmer=turkish')", ''],
            'a language that ParadeDB does not know' => ['ukrainian', '0.28.4', 'pdb.simple', ''],
            'no language' => ['simple', '0.29.0-rc.0', 'pdb.simple', ''],
            'an older version names the key' => [
                'simple', '0.25.3', 'pdb.simple', " WITH (key_field = 'id')",
            ],
            'the last version that names the key' => ['simple', '0.25.9', 'pdb.simple', " WITH (key_field = 'id')"],
            'the first version that finds the key by itself' => ['simple', '0.26.0', 'pdb.simple', ''],
            'a stemmer and the empty words of another language' => [
                'german', '0.28.4', "pdb.simple('stemmer=german', 'stopwords_language=german')", '',
            ],
        ];
    }

    public function testImportantFieldAddsMoreToTheScore(): void
    {
        self::assertSame(
            '(ta ||| :rank::text::pdb.boost(1.000000) OR tb ||| :rank::text::pdb.boost(0.600000)'
            . ' OR tc ||| :rank::text::pdb.boost(0.200000) OR td ||| :rank::text::pdb.boost(0.010000))',
            (new ParadeDb())->match(':rank', ['A' => 1.0, 'B' => 0.6, 'D' => 0.0])
        );
    }

    public function testTyposAreForgivenUpToTwoLetters(): void
    {
        $paradeDb = new ParadeDb();
        self::assertStringStartsWith('(ta ||| :w::text::pdb.fuzzy(1)::pdb.boost(1.000000) OR ', $paradeDb->match(':w', [], 1));
        self::assertStringStartsWith('(ta ||| :w::text::pdb.fuzzy(2)::pdb.boost(', $paradeDb->match(':w', [], 5));
        self::assertStringEndsWith(')', $paradeDb->match(':w', [], 1));
    }
}
