<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Text;

/**
 * A text turned into a key that Postgres can compare byte by byte, which is several times faster than comparing by the
 * rules of a language, and still gives the order of its alphabet: "é" beside "e", "ґ" after "г", any case alike.
 */
class SortKey
{
    /** @var array<string, \Collator> */
    private array $collators = [];

    /**
     * @param string $text
     * @param string $locale Language of the store; an unknown one gets the order that suits most languages
     */
    public function of(string $text, string $locale = 'root'): string
    {
        $key = $this->collator($locale)->getSortKey(mb_scrub($text, 'UTF-8'));
        // Every byte becomes a character with the same number: this keeps the order and is a valid text for Postgres
        return $key === false ? mb_strtolower($text) : mb_convert_encoding(rtrim($key, "\0"), 'UTF-8', 'ISO-8859-1');
    }

    private function collator(string $locale): \Collator
    {
        if (!isset($this->collators[$locale])) {
            $this->collators[$locale] = new \Collator($locale);
            // Letters and their marks matter, the case does not
            $this->collators[$locale]->setStrength(\Collator::SECONDARY);
        }
        return $this->collators[$locale];
    }
}
