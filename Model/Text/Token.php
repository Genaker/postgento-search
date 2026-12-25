<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Text;

/**
 * A filter value as it is kept in the index: "color=5". OpenSearch treats 5, "5" and 5.0 in a number field as one
 * value, so numbers are written one way here, both when a document is saved and when a filter is applied.
 */
class Token
{
    public const MAX_LENGTH = 100;

    public function value(mixed $value): ?string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value)) {
            return (string)$value;
        }
        if (is_float($value)) {
            return $this->number(sprintf('%.6F', $value));
        }
        if (!is_string($value) || $value === '' || strlen($value) > self::MAX_LENGTH) {
            return null;
        }
        return $this->isNumber($value) ? $this->number($value) : $value;
    }

    public function of(string $field, string $value): string
    {
        return $field . '=' . $value;
    }

    /**
     * A number, but not a code such as "00123" that only looks like one
     */
    public function isNumber(mixed $value): bool
    {
        return is_int($value) || is_float($value)
            || (is_string($value) && preg_match('/^-?(0|[1-9]\d*)(\.\d+)?$/', $value) === 1);
    }

    /**
     * A date as Magento writes it for OpenSearch, in seconds, so that dates are compared as numbers
     */
    public function time(mixed $value): ?float
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}/', $value) !== 1) {
            return null;
        }
        $date = date_create_immutable($value, new \DateTimeZone('UTC'));
        return $date ? (float)$date->getTimestamp() : null;
    }

    private function number(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
