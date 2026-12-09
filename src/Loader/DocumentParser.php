<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\YamlParser\YamlParser;
use Throwable;
use Traversable;

final class DocumentParser
{
    /**
     * @return array<string, mixed>
     */
    public function parse(string $path): array
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new ReferenceResolutionException(sprintf('Unable to read referenced document "%s".', $path));
        }

        try {
            if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'json') {
                $parsed = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            } else {
                $parsed = (new YamlParser())->parsePlainArray($contents);
            }
        } catch (Throwable $exception) {
            throw new ReferenceResolutionException(
                sprintf('Unable to parse OpenAPI document "%s": %s', $path, $exception->getMessage()),
                0,
                $exception,
            );
        }

        $parsed = self::normalise($parsed);
        if (!is_array($parsed)) {
            throw new ReferenceResolutionException(
                sprintf('OpenAPI document "%s" must contain an object or array.', $path),
            );
        }

        return $parsed;
    }

    private static function normalise(mixed $value): mixed
    {
        if ($value instanceof Traversable) {
            $value = iterator_to_array($value);
        }

        if (is_array($value)) {
            $normalised = [];
            foreach ($value as $key => $item) {
                $normalised[$key] = self::normalise($item);
            }

            return $normalised;
        }

        return $value;
    }
}
