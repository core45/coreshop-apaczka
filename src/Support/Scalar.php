<?php

declare(strict_types=1);

namespace Core45\Apaczka\Support;

/**
 * Reads values from Apaczka answers and host rows defensively: their shapes are not guaranteed.
 */
final class Scalar
{
    /**
     * A trimmed, non-empty string from a string or number; null for anything else (a bool, an
     * array, null) or a blank value.
     */
    public static function string(mixed $value): ?string
    {
        return is_scalar($value) && !is_bool($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    /**
     * A trimmed string from any scalar, cut to $limit characters when given; '' for anything else.
     */
    public static function text(mixed $value, ?int $limit = null): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        $text = trim((string) $value);

        return $limit === null ? $text : mb_substr($text, 0, $limit);
    }
}
