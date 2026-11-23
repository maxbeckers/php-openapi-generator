<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Document;

/**
 * Identifies reference-bearing OpenAPI and JSON Schema locations.
 */
final class ReferenceContext
{
    public static function child(string $context, string $key, bool $openApi32): string
    {
        if ($context === 'data') {
            return 'data';
        }
        if (str_ends_with($context, '-map') || str_ends_with($context, '-list')) {
            return substr($context, 0, (int) strrpos($context, '-'));
        }
        if (str_starts_with($key, 'x-')) {
            return 'data';
        }

        return match ($context) {
            'document' => match ($key) {
                'components' => 'components',
                'paths', 'webhooks' => 'path-map',
                default => 'data',
            },
            'components' => match ($key) {
                'schemas' => 'schema-map',
                'parameters', 'headers' => 'parameter-map',
                'responses' => 'response-map',
                'requestBodies' => 'body-map',
                'callbacks' => 'callback-map',
                'examples' => 'example-map',
                'securitySchemes', 'links' => 'reference-map',
                'pathItems' => 'path-map',
                default => 'data',
            },
            'path' => match ($key) {
                'get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace' => 'operation',
                'query' => $openApi32 ? 'operation' : 'data',
                'parameters' => 'parameter-list',
                default => 'data',
            },
            'operation' => match ($key) {
                'parameters' => 'parameter-list',
                'responses' => 'response-map',
                'requestBody' => 'body',
                'callbacks' => 'callback-map',
                default => 'data',
            },
            'callback' => 'path',
            'parameter' => match ($key) {
                'schema' => 'schema',
                'content' => 'media-map',
                'examples' => 'example-map',
                default => 'data',
            },
            'body', 'response' => match ($key) {
                'content' => 'media-map',
                'headers' => 'parameter-map',
                'links' => 'reference-map',
                default => 'data',
            },
            'media' => match ($key) {
                'schema' => 'schema',
                'examples' => 'example-map',
                'encoding' => 'encoding-map',
                default => 'data',
            },
            'encoding' => $key === 'headers' ? 'parameter-map' : 'data',
            'schema' => match ($key) {
                'properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas', 'dependencies' => 'schema-map',
                'allOf', 'oneOf', 'anyOf', 'prefixItems' => 'schema-list',
                'items', 'additionalProperties', 'not', 'if', 'then', 'else', 'contains',
                'unevaluatedProperties', 'unevaluatedItems', 'propertyNames', 'contentSchema', 'additionalItems' => 'schema',
                default => 'data',
            },
            default => 'data',
        };
    }
}
