<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight;

final class PhpIdentifier
{
    private const PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/D';

    public static function isValid(mixed $name): bool
    {
        return is_string($name) && preg_match(self::PATTERN, $name) === 1;
    }
}
