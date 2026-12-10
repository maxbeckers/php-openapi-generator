<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

final class JsonPointer
{
    /**
     * @param array<string, mixed> $document
     */
    public static function evaluate(array $document, string $fragment, string $path, string $reference): mixed
    {
        if ($fragment === '') {
            return $document;
        }

        $current = $document;
        foreach (explode('/', substr($fragment, 1)) as $encodedToken) {
            if (preg_match('/~(?![01])/', $encodedToken) === 1) {
                throw new ReferenceResolutionException(
                    sprintf('Invalid JSON Pointer escape in reference "%s". Only "~0" and "~1" are valid.', $reference),
                );
            }

            $token = self::decodeToken($encodedToken);
            if (!is_array($current) || !array_key_exists($token, $current)) {
                throw new ReferenceResolutionException(
                    sprintf('JSON Pointer "%s" was not found in document "%s" for reference "%s".', $fragment, $path, $reference),
                );
            }

            $current = $current[$token];
        }

        return $current;
    }

    /**
     * @return array{string, string}|null
     */
    public static function componentFromFragment(string $fragment): ?array
    {
        if ($fragment === '') {
            return null;
        }

        $tokens = explode('/', substr($fragment, 1));
        if (count($tokens) !== 3 || $tokens[0] !== OpenApi::COMPONENTS) {
            return null;
        }

        foreach ($tokens as &$token) {
            if (preg_match('/~(?![01])/', $token) === 1) {
                return null;
            }
            $token = self::decodeToken($token);
        }

        return [$tokens[1], $tokens[2]];
    }

    public static function encodeToken(string $token): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $token);
    }

    private static function decodeToken(string $token): string
    {
        return str_replace(['~1', '~0'], ['/', '~'], $token);
    }
}
