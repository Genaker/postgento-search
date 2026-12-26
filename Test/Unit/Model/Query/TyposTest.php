<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Query;

use Genaker\PgSearch\Model\Db;
use Genaker\PgSearch\Model\Index\ParadeDb;
use Genaker\PgSearch\Model\Query\Typos;
use Genaker\PgSearch\Model\Text\Words;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TyposTest extends TestCase
{
    private const INDEX = ['text' => 't_x', 'meta' => ['ranking' => 'paradedb', 'bm25' => 'i', 'cfg' => 'english']];

    /** @var array<int, array{0: string, 1: array}> */
    private array $asked = [];

    /**
     * @param string[]|null $meaningful Words that are not empty ones of the language; all of them by default
     * @param string[] $known Words that are in a product as they are typed
     */
    private function typos(bool $enabled = true, ?array $meaningful = null, array $known = []): Typos
    {
        $this->asked = [];
        $db = $this->createStub(Db::class);
        $db->method('arrayLiteral')->willReturnCallback(static fn (array $values) => '{' . implode(',', $values) . '}');
        $db->method('rows')->willReturnCallback(function (string $sql, array $params) use ($meaningful, $known) {
            $this->asked[] = [$sql, $params];
            if (str_contains($sql, 'to_tsvector')) {
                $words = explode(',', trim((string)$params[1], '{}'));
                return array_map(
                    static fn (string $word) => [$word, (int)in_array($word, $known, true)],
                    $meaningful ?? $words
                );
            }
            return [['12'], ['5']];
        });
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturn($enabled);
        return new Typos($db, new Words(), new ParadeDb(), $config, $this->createStub(LoggerInterface::class));
    }

    public function testWordsWithATypoAreLookedForInEveryField(): void
    {
        self::assertSame([12, 5], $this->typos()->find(self::INDEX, 'Red swetter'));
        self::assertSame(
            [
                'SELECT word, (EXISTS (SELECT 1 FROM "t_x" WHERE fts @@ to_tsquery(?::regconfig, word)))::int AS known'
                . ' FROM unnest(?::text[]) AS word WHERE length(to_tsvector(?::regconfig, word)) > 0',
                ['english', '{red,swetter}', 'english'],
            ],
            $this->asked[0]
        );
        [$sql, $params] = $this->asked[1];
        self::assertSame([':t0' => 'red', ':t1' => 'swetter'], $params);
        self::assertStringStartsWith('SELECT id FROM "t_x" WHERE ((ta ||| :t0::text::pdb.boost(', $sql);
        self::assertStringContainsString(') OR (ta ||| :t1::text::pdb.fuzzy(1)::pdb.boost(', $sql);
        self::assertStringEndsWith(')) ORDER BY pdb.score(id) DESC LIMIT 100', $sql);
    }

    public function testProductsThatCustomersDoNotSeeAreLeftOut(): void
    {
        $index = self::INDEX;
        $index['meta']['hidden'] = true;
        $this->typos()->find($index, 'Red swetter');
        self::assertStringContainsString('to_tsquery(?::regconfig, word) AND NOT hidden)', $this->asked[0][0]);
        self::assertStringContainsString(')) AND NOT hidden ORDER BY', $this->asked[1][0]);
    }

    public function testSearchForAllTheWordsStaysOne(): void
    {
        self::assertSame([12, 5], $this->typos()->find(self::INDEX, 'Red swetter', true));
        self::assertStringContainsString(') AND (ta ||| :t1::text::pdb.fuzzy(1)::pdb.boost(', $this->asked[1][0]);
        self::assertStringNotContainsString(') OR (', $this->asked[1][0]);
    }

    public function testWordsThatAreInTheIndexHaveNoTypo(): void
    {
        // The search found nothing because a filter left the products out, as "shirt" in the category of skirts,
        // or because no product has all the words, as "blue jacket" where there are blue rackets and red jackets
        self::assertSame([], $this->typos(true, null, ['shirt'])->find(self::INDEX, 'shirt'));
        self::assertCount(1, $this->asked);
        self::assertSame([], $this->typos(true, null, ['blue', 'jacket'])->find(self::INDEX, 'blue jacket', true));
        self::assertCount(1, $this->asked);
    }

    public function testOnlyTheWordThatNoProductHasMayDiffer(): void
    {
        self::assertSame([12, 5], $this->typos(true, null, ['blue'])->find(self::INDEX, 'blue jaket', true));
        $sql = $this->asked[1][0];
        self::assertStringContainsString('(ta ||| :t0::text::pdb.boost(', $sql, '"blue" is taken as it is typed');
        self::assertStringContainsString(') AND (ta ||| :t1::text::pdb.fuzzy(1)::pdb.boost(', $sql);
        self::assertSame(4, substr_count($sql, 'pdb.fuzzy'), 'only the four fields of "jaket"');
    }

    public function testLongWordMayDifferByTwoLetters(): void
    {
        $this->typos()->find(self::INDEX, 'waterproff');
        self::assertStringContainsString(':t0::text::pdb.fuzzy(2)', $this->asked[1][0]);
    }

    #[DataProvider('lengths')]
    public function testLettersThatMayDifferFollowTheLengthOfTheWord(string $word, ?int $letters): void
    {
        $this->typos()->find(self::INDEX, $word);
        if ($letters === null) {
            self::assertSame([], $this->asked, 'the word is taken as it is typed');
            return;
        }
        self::assertSame(4, substr_count($this->asked[1][0], sprintf('pdb.fuzzy(%d)', $letters)));
        self::assertSame(4, substr_count($this->asked[1][0], 'pdb.fuzzy('));
    }

    public static function lengths(): array
    {
        return [
            'three letters' => ['cap', null],
            'four letters, the shortest that is guessed' => ['coat', 1],
            'eight letters, the longest with one letter' => ['umbrella', 1],
            'nine letters, the shortest with two letters' => ['umbrellas', 2],
            // Letters are counted, and not bytes: these five letters are ten bytes
            'five Cyrillic letters' => ['шапка', 1],
            'three Cyrillic letters, six bytes' => ['чай', null],
            'nine Cyrillic letters' => ['рукавички', 2],
            'a digit makes it an article number' => ['umbrella2', null],
        ];
    }

    #[DataProvider('nothingToForgive')]
    public function testDatabaseIsNotAskedWhenThereIsNothingToForgive(array $index, string $text, bool $enabled): void
    {
        self::assertSame([], $this->typos($enabled)->find($index, $text));
        self::assertSame([], $this->asked);
    }

    public static function nothingToForgive(): array
    {
        $other = ['text' => 't_x', 'meta' => ['ranking' => 'textsearch', 'bm25' => 'i']];
        $unfinished = ['text' => 't_x', 'meta' => ['ranking' => 'paradedb']];
        return [
            'a category page' => [self::INDEX, '', true],
            'an article number' => [self::INDEX, '24-MB01', true],
            'short words' => [self::INDEX, 'red cap', true],
            'switched off' => [self::INDEX, 'swetter', false],
            'an index that ParadeDB does not rank' => [$other, 'swetter', true],
            'an index that is still being built' => [$unfinished, 'swetter', true],
        ];
    }

    public function testEmptyWordsOfTheLanguageAreLeftOut(): void
    {
        self::assertSame([], $this->typos(true, ['red'])->find(self::INDEX, 'red with from'));
        self::assertCount(1, $this->asked);
        self::assertSame([12, 5], $this->typos(true, ['swetter'])->find(self::INDEX, 'swetter with'));
        self::assertSame([':t0' => 'swetter'], $this->asked[1][1]);
    }

    public function testSearchByWordsStaysWhenParadeDbFails(): void
    {
        $db = $this->createStub(Db::class);
        $db->method('rows')->willThrowException(new \PDOException('no index'));
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturn(true);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        self::assertSame([], (new Typos($db, new Words(), new ParadeDb(), $config, $logger))->find(self::INDEX, 'swetter'));
    }
}
