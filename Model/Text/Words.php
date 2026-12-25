<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Text;

/**
 * Splits text into words the same way for the index and for the query: everything that is not a letter or a digit
 * separates words. Postgres would otherwise read "24-MB01" as "24" and "-mb01", and a search for "MB01" would miss it.
 */
class Words
{
    private const MAX_QUERY_WORDS = 32;
    /** Latin letters with marks, ready-made or put together from two characters */
    private const MARKED = '/[\x{C0}-\x{24F}\x{1E00}-\x{1EFF}\x{300}-\x{36F}]/u';

    private ?\Transliterator $plainLatin = null;

    /**
     * Text of a document field, ready for the full-text index
     */
    public function clean(string $text): string
    {
        // One broken character, for example after a cut by bytes, would otherwise lose the whole text
        $text = mb_scrub($text, 'UTF-8');
        if (str_contains($text, '<')) {
            $text = strip_tags(str_replace('<', ' <', $text));
        }
        if (str_contains($text, '&')) {
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return trim((string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $this->withoutMarks($text)));
    }

    /**
     * @return string[] Words of a search phrase, lowercase, with letters and digits only
     */
    public function split(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($this->withoutMarks($text)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_slice($words, 0, self::MAX_QUERY_WORDS);
    }

    /**
     * People type "creme" for "crème". Only Latin letters change: in Ukrainian "ї" and "й" are letters of their own.
     */
    private function withoutMarks(string $text): string
    {
        if (preg_match(self::MARKED, $text) !== 1) {
            return $text;
        }
        // Building the rules costs more than using them, so they are built once
        $this->plainLatin ??= \Transliterator::create('NFC; Latin-ASCII');
        $plain = $this->plainLatin?->transliterate($text);
        return is_string($plain) ? $plain : $text;
    }
}
