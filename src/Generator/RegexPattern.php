<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

final class RegexPattern
{
    public static function toPcre(string $pattern): string
    {
        $converted = '';
        $length = strlen($pattern);
        for ($offset = 0; $offset < $length;) {
            if ($pattern[$offset] !== '\\') {
                $converted .= $pattern[$offset];
                ++$offset;

                continue;
            }

            $start = $offset;
            while ($offset < $length && $pattern[$offset] === '\\') {
                ++$offset;
            }
            $backslashes = $offset - $start;
            if ($backslashes % 2 === 1 && ($pattern[$offset] ?? null) === 'u') {
                $unicode = self::unicodeEscape($pattern, $offset);
                if ($unicode !== null) {
                    [$escape, $consumed] = $unicode;
                    $converted .= str_repeat('\\', $backslashes - 1) . $escape;
                    $offset += $consumed;

                    continue;
                }
            }

            $converted .= str_repeat('\\', $backslashes);
        }

        return $converted;
    }

    /**
     * @return array{string, int}|null
     */
    private static function unicodeEscape(string $pattern, int $offset): ?array
    {
        $length = strlen($pattern);
        $start = $offset + 1;
        if (($pattern[$start] ?? null) === '{') {
            $end = strpos($pattern, '}', $start + 1);
            if ($end === false) {
                return null;
            }
            $codePoint = substr($pattern, $start + 1, $end - $start - 1);
            if (preg_match('/^[0-9A-Fa-f]{1,6}$/', $codePoint) !== 1) {
                return null;
            }
            $value = self::hexadecimalValue($codePoint);
            if ($value > 0x10FFFF) {
                return null;
            }

            return [self::pcreCodePoint($value), $end - $offset + 1];
        }

        $codePoint = substr($pattern, $start, 4);
        if (strlen($codePoint) !== 4 || preg_match('/^[0-9A-Fa-f]{4}$/', $codePoint) !== 1) {
            return null;
        }

        $value = self::hexadecimalValue($codePoint);
        $consumed = 5;
        if ($value >= 0xD800 && $value <= 0xDBFF
            && substr($pattern, $offset + $consumed, 2) === '\\u'
        ) {
            $lowSurrogate = substr($pattern, $offset + $consumed + 2, 4);
            if (strlen($lowSurrogate) === 4 && preg_match('/^[0-9A-Fa-f]{4}$/', $lowSurrogate) === 1) {
                $lowValue = self::hexadecimalValue($lowSurrogate);
                if ($lowValue >= 0xDC00 && $lowValue <= 0xDFFF) {
                    $value = 0x10000 + (($value - 0xD800) << 10) + ($lowValue - 0xDC00);
                    $consumed += 6;
                }
            }
        }

        return [self::pcreCodePoint($value), $consumed];
    }

    private static function hexadecimalValue(string $hex): int
    {
        $value = 0;
        foreach (str_split(strtolower($hex)) as $digit) {
            $value = ($value * 16) + (strpos('0123456789abcdef', $digit) ?: 0);
        }

        return $value;
    }

    private static function pcreCodePoint(int $value): string
    {
        $hex = strtoupper(dechex($value));
        if ($value <= 0xFFFF) {
            $hex = str_pad($hex, 4, '0', STR_PAD_LEFT);
        }

        return '\\x{' . $hex . '}';
    }
}
