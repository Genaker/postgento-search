<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Vector;

/**
 * The text of a product that is sent to the AI service: its name and description, cut when they are long. Prices, codes
 * and stock are left out, so a change in them does not mean a new vector.
 */
class DocumentText
{
    public function __construct(private readonly Settings $settings)
    {
    }

    public function build(array $document): string
    {
        $parts = [];
        foreach (['name', 'short_description', 'description'] as $field) {
            $value = $document[$field] ?? '';
            $value = mb_scrub((string)(is_array($value) ? reset($value) : $value), 'UTF-8');
            // A configurable product carries the names of its variants after its own
            $value = $field === 'name' ? (string)strtok($value, "\n") : $value;
            $text = html_entity_decode((string)preg_replace('/<[^>]*>/', ' ', $value), ENT_QUOTES | ENT_HTML5);
            $text = trim((string)preg_replace('/\s+/u', ' ', $text));
            if ($text !== '') {
                $parts[] = $text;
            }
        }
        return $this->cut(implode('. ', $parts), $this->settings->textLength());
    }

    /**
     * Cuts between words, unless the last word is so long that much of the text would be lost
     */
    private function cut(string $text, int $length): string
    {
        if ($length === 0 || mb_strlen($text) <= $length) {
            return $text;
        }
        $space = (int)mb_strrpos(mb_substr($text, 0, $length + 1), ' ');
        return mb_substr($text, 0, $space > $length * 0.8 ? $space : $length);
    }
}
