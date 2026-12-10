<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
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
                strings: [OpenApi::OPENAPI],
                objects: [OpenApi::INFO => OpenApi::INFO, OpenApi::COMPONENTS => OpenApi::COMPONENTS],
                maps: [OpenApi::PATHS => 'path', OpenApi::WEBHOOKS => 'path'],
                lists: [OpenApi::SERVERS => 'server', OpenApi::TAGS => 'tag', OpenApi::SECURITY => OpenApi::SECURITY],
            ),
            OpenApi::INFO => new StructureNodeRule(strings: [OpenApi::TITLE, 'version', OpenApi::DESCRIPTION]),
            'server' => new StructureNodeRule(strings: ['url', OpenApi::DESCRIPTION]),
            'tag' => new StructureNodeRule(strings: $openApi32
                ? [OpenApi::NAME, OpenApi::DESCRIPTION, 'parent', 'kind']
                : [OpenApi::NAME, OpenApi::DESCRIPTION]),
            OpenApi::COMPONENTS => new StructureNodeRule(
                strings: [OpenApi::DESCRIPTION, OpenApi::SUMMARY],
                maps: [
                    OpenApi::SCHEMAS => OpenApi::SCHEMA,
                    OpenApi::PARAMETERS => 'parameter',
                    OpenApi::REQUEST_BODIES => 'body',
                    OpenApi::RESPONSES => 'response',
                    OpenApi::SECURITY_SCHEMES => 'scheme',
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
                strings: [OpenApi::DESCRIPTION, OpenApi::SUMMARY],
                objects: $pathOperations,
                lists: [OpenApi::PARAMETERS => 'parameter'],
            ),
            'operation' => new StructureNodeRule(
                strings: [OpenApi::DESCRIPTION, OpenApi::SUMMARY, OpenApi::OPERATION_ID],
                booleans: [OpenApi::DEPRECATED],
                objects: [OpenApi::REQUEST_BODY => 'body'],
                maps: [OpenApi::RESPONSES => 'response'],
                lists: [OpenApi::PARAMETERS => 'parameter', OpenApi::SECURITY => OpenApi::SECURITY],
                stringLists: [OpenApi::TAGS],
            ),
        ];
    }

    /** @return array<string, StructureNodeRule> */
    private static function parameterRules(): array
    {
        return [
            'parameter' => new StructureNodeRule(
                strings: [OpenApi::NAME, OpenApi::IN, OpenApi::DESCRIPTION, OpenApi::STYLE],
                booleans: [OpenApi::REQUIRED, OpenApi::DEPRECATED, OpenApi::EXPLODE, OpenApi::ALLOW_RESERVED],
                objects: [OpenApi::SCHEMA => OpenApi::SCHEMA],
            ),
            'body' => new StructureNodeRule(
                strings: [OpenApi::DESCRIPTION, OpenApi::SUMMARY],
                booleans: [OpenApi::REQUIRED],
                maps: [OpenApi::CONTENT => 'media'],
            ),
            'response' => new StructureNodeRule(
                strings: [OpenApi::DESCRIPTION, OpenApi::SUMMARY],
                maps: [OpenApi::CONTENT => 'media'],
            ),
            'media' => new StructureNodeRule(
                strings: [OpenApi::DESCRIPTION, OpenApi::SUMMARY],
                objects: [OpenApi::SCHEMA => OpenApi::SCHEMA],
                maps: [OpenApi::ENCODING => OpenApi::ENCODING],
            ),
            OpenApi::ENCODING => new StructureNodeRule(
                strings: ['contentType', OpenApi::STYLE],
                booleans: [OpenApi::EXPLODE, OpenApi::ALLOW_RESERVED],
                maps: [OpenApi::HEADERS => 'header'],
            ),
            'header' => new StructureNodeRule(
                strings: [OpenApi::DESCRIPTION, OpenApi::STYLE],
                booleans: [OpenApi::REQUIRED, OpenApi::DEPRECATED, OpenApi::EXPLODE],
                objects: [OpenApi::SCHEMA => OpenApi::SCHEMA],
            ),
            'scheme' => new StructureNodeRule(strings: [OpenApi::TYPE, OpenApi::DESCRIPTION, OpenApi::NAME, OpenApi::IN, 'scheme', 'bearerFormat']),
        ];
    }

    /** @return array<string, StructureNodeRule> */
    private static function schemaRules(): array
    {
        return [
            OpenApi::SCHEMA => new StructureNodeRule(
                strings: [OpenApi::DESCRIPTION, OpenApi::FORMAT, OpenApi::PATTERN],
                booleans: [OpenApi::NULLABLE, OpenApi::DEPRECATED, OpenApi::READ_ONLY, OpenApi::WRITE_ONLY, OpenApi::UNIQUE_ITEMS],
                objects: [
                    OpenApi::ITEMS => OpenApi::SCHEMA,
                    OpenApi::NOT => OpenApi::SCHEMA,
                    OpenApi::IF => OpenApi::SCHEMA,
                    OpenApi::THEN => OpenApi::SCHEMA,
                    OpenApi::ELSE => OpenApi::SCHEMA,
                    OpenApi::DISCRIMINATOR => OpenApi::DISCRIMINATOR,
                ],
                maps: [OpenApi::PROPERTIES => OpenApi::SCHEMA],
                lists: [OpenApi::ALL_OF => OpenApi::SCHEMA, OpenApi::ONE_OF => OpenApi::SCHEMA, OpenApi::ANY_OF => OpenApi::SCHEMA],
                stringLists: [OpenApi::REQUIRED],
            ),
            OpenApi::DISCRIMINATOR => new StructureNodeRule(strings: ['propertyName']),
            OpenApi::SECURITY => new StructureNodeRule(),
        ];
    }
}
