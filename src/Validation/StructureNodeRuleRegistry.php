<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation;

use MaxBeckers\OpenApiGenerator\Spec\PathItem;

final class StructureNodeRuleRegistry
{
    /** @return array<string, StructureNodeRule> */
    public static function forVersion(bool $openApi32): array
    {
        return self::documentRules($openApi32)
            + self::operationRules($openApi32)
            + self::parameterRules()
            + self::schemaRules();
    }

    /** @return array<string, StructureNodeRule> */
    private static function documentRules(bool $openApi32): array
    {
        return [
            'document' => new StructureNodeRule(
                strings: ['openapi'],
                objects: ['info' => 'info', 'components' => 'components'],
                maps: ['paths' => 'path', 'webhooks' => 'path'],
                lists: ['servers' => 'server', 'tags' => 'tag', 'security' => 'security'],
            ),
            'info' => new StructureNodeRule(strings: ['title', 'version', 'description']),
            'server' => new StructureNodeRule(strings: ['url', 'description']),
            'tag' => new StructureNodeRule(strings: $openApi32
                ? ['name', 'description', 'parent', 'kind']
                : ['name', 'description']),
            'components' => new StructureNodeRule(
                strings: ['description', 'summary'],
                maps: [
                    'schemas' => 'schema',
                    'parameters' => 'parameter',
                    'requestBodies' => 'body',
                    'responses' => 'response',
                    'securitySchemes' => 'scheme',
                ],
            ),
        ];
    }

    /** @return array<string, StructureNodeRule> */
    private static function operationRules(bool $openApi32): array
    {
        $pathOperations = array_fill_keys(PathItem::METHODS, 'operation');
        if (!$openApi32) {
            unset($pathOperations['query']);
        }

        return [
            'path' => new StructureNodeRule(
                strings: ['description', 'summary'],
                objects: $pathOperations,
                lists: ['parameters' => 'parameter'],
            ),
            'operation' => new StructureNodeRule(
                strings: ['description', 'summary', 'operationId'],
                booleans: ['deprecated'],
                objects: ['requestBody' => 'body'],
                maps: ['responses' => 'response'],
                lists: ['parameters' => 'parameter', 'security' => 'security'],
                stringLists: ['tags'],
            ),
        ];
    }

    /** @return array<string, StructureNodeRule> */
    private static function parameterRules(): array
    {
        return [
            'parameter' => new StructureNodeRule(
                strings: ['name', 'in', 'description', 'style'],
                booleans: ['required', 'deprecated', 'explode', 'allowReserved'],
                objects: ['schema' => 'schema'],
            ),
            'body' => new StructureNodeRule(
                strings: ['description', 'summary'],
                booleans: ['required'],
                maps: ['content' => 'media'],
            ),
            'response' => new StructureNodeRule(
                strings: ['description', 'summary'],
                maps: ['content' => 'media'],
            ),
            'media' => new StructureNodeRule(
                strings: ['description', 'summary'],
                objects: ['schema' => 'schema'],
                maps: ['encoding' => 'encoding'],
            ),
            'encoding' => new StructureNodeRule(
                strings: ['contentType', 'style'],
                booleans: ['explode', 'allowReserved'],
                maps: ['headers' => 'header'],
            ),
            'header' => new StructureNodeRule(
                strings: ['description', 'style'],
                booleans: ['required', 'deprecated', 'explode'],
                objects: ['schema' => 'schema'],
            ),
            'scheme' => new StructureNodeRule(strings: ['type', 'description', 'name', 'in', 'scheme', 'bearerFormat']),
        ];
    }

    /** @return array<string, StructureNodeRule> */
    private static function schemaRules(): array
    {
        return [
            'schema' => new StructureNodeRule(
                strings: ['description', 'format', 'pattern'],
                booleans: ['nullable', 'deprecated', 'readOnly', 'writeOnly', 'uniqueItems'],
                objects: [
                    'items' => 'schema',
                    'not' => 'schema',
                    'if' => 'schema',
                    'then' => 'schema',
                    'else' => 'schema',
                    'discriminator' => 'discriminator',
                ],
                maps: ['properties' => 'schema'],
                lists: ['allOf' => 'schema', 'oneOf' => 'schema', 'anyOf' => 'schema'],
                stringLists: ['required'],
            ),
            'discriminator' => new StructureNodeRule(strings: ['propertyName']),
            'security' => new StructureNodeRule(),
        ];
    }
}
