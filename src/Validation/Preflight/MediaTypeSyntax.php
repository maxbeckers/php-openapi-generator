<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight;

/**
 * Syntax rules for media types written into request Content-Type headers.
 */
final class MediaTypeSyntax
{
    public const JSON = 'application/json';
    public const MULTIPART = 'multipart/form-data';
    public const FORM_URL_ENCODED = 'application/x-www-form-urlencoded';

    private const HEADER_PATTERN = '/^[A-Za-z0-9!#$&^_.+-]+\/[A-Za-z0-9!#$&^_.+-]+(?:\s*;[^\r\n]*)?$/';
    private const CONTROL_CHARACTER_PATTERN = '/[\x00-\x08\x0A-\x1F\x7F]/';
    private const JSON_SUFFIX = '+json';

    public static function isValidHeaderValue(string $type): bool
    {
        return preg_match(self::HEADER_PATTERN, $type) === 1
            && preg_match(self::CONTROL_CHARACTER_PATTERN, $type) !== 1;
    }

    /** Lower-cases the media type and strips its parameters. */
    public static function essence(string $type): string
    {
        return strtolower(trim(explode(';', $type, 2)[0]));
    }

    public static function isJson(string $essence): bool
    {
        return $essence === self::JSON || str_ends_with($essence, self::JSON_SUFFIX);
    }
}
