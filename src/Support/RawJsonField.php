<?php

declare(strict_types=1);

namespace Core45\Apaczka\Support;

/**
 * Reads the exact source text of one top-level member of a JSON object, so a signature can be
 * checked over the bytes that were sent rather than over a re-encoded value.
 *
 * The scan tracks string literals (with escapes) and nesting depth. Null when the body is not
 * a JSON object, the member is missing, or the member occurs more than once: json_decode keeps
 * the last duplicate, so a forged second member must never sit behind a verified first one.
 */
final class RawJsonField
{
    public static function extract(string $body, string $field): ?string
    {
        $length = strlen($body);
        $position = self::skipWhitespace($body, 0, $length);

        if ($position >= $length || $body[$position] !== '{') {
            return null;
        }

        $position = self::skipWhitespace($body, $position + 1, $length);
        $found = null;

        if ($position < $length && $body[$position] === '}') {
            return null;
        }

        while ($position < $length) {
            if ($body[$position] !== '"') {
                return null;
            }

            $keyEnd = self::stringEnd($body, $position, $length);

            if ($keyEnd === null) {
                return null;
            }

            $key = json_decode(substr($body, $position, $keyEnd - $position));
            $position = self::skipWhitespace($body, $keyEnd, $length);

            if ($position >= $length || $body[$position] !== ':') {
                return null;
            }

            $valueStart = self::skipWhitespace($body, $position + 1, $length);
            $valueEnd = self::valueEnd($body, $valueStart, $length);

            if ($valueEnd === null || $valueEnd === $valueStart) {
                return null;
            }

            if ($key === $field) {
                if ($found !== null) {
                    return null;
                }

                $found = substr($body, $valueStart, $valueEnd - $valueStart);
            }

            $position = self::skipWhitespace($body, $valueEnd, $length);

            if ($position >= $length) {
                return null;
            }

            if ($body[$position] === '}') {
                return self::skipWhitespace($body, $position + 1, $length) === $length ? $found : null;
            }

            if ($body[$position] !== ',') {
                return null;
            }

            $position = self::skipWhitespace($body, $position + 1, $length);
        }

        return null;
    }

    private static function skipWhitespace(string $body, int $position, int $length): int
    {
        while ($position < $length && in_array($body[$position], [' ', "\t", "\n", "\r"], true)) {
            $position++;
        }

        return $position;
    }

    /**
     * The offset just past the closing quote of the string literal opening at $position.
     */
    private static function stringEnd(string $body, int $position, int $length): ?int
    {
        for ($index = $position + 1; $index < $length; $index++) {
            if ($body[$index] === '\\') {
                $index++;

                continue;
            }

            if ($body[$index] === '"') {
                return $index + 1;
            }
        }

        return null;
    }

    /**
     * The offset just past the value starting at $position: a string, an object or array (to its
     * matching bracket), or a bare literal up to the next comma, closing brace or whitespace.
     */
    private static function valueEnd(string $body, int $position, int $length): ?int
    {
        if ($position >= $length) {
            return null;
        }

        if ($body[$position] === '"') {
            return self::stringEnd($body, $position, $length);
        }

        if ($body[$position] === '{' || $body[$position] === '[') {
            $depth = 0;

            for ($index = $position; $index < $length; $index++) {
                $char = $body[$index];

                if ($char === '"') {
                    $end = self::stringEnd($body, $index, $length);

                    if ($end === null) {
                        return null;
                    }

                    $index = $end - 1;

                    continue;
                }

                if ($char === '{' || $char === '[') {
                    $depth++;
                } elseif ($char === '}' || $char === ']') {
                    $depth--;

                    if ($depth === 0) {
                        return $index + 1;
                    }
                }
            }

            return null;
        }

        $index = $position;

        while ($index < $length && !in_array($body[$index], [',', '}', ' ', "\t", "\n", "\r"], true)) {
            $index++;
        }

        return $index;
    }
}
