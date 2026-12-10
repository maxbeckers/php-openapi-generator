<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Spec;

final class OpenApi
{
    public const OPENAPI = 'openapi';
    public const INFO = 'info';
    public const SERVERS = 'servers';
    public const PATHS = 'paths';
    public const WEBHOOKS = 'webhooks';
    public const COMPONENTS = 'components';
    public const SCHEMAS = 'schemas';
    public const RESPONSES = 'responses';
    public const PARAMETERS = 'parameters';
    public const REQUEST_BODIES = 'requestBodies';
    public const SECURITY_SCHEMES = 'securitySchemes';
    public const PATH_ITEMS = 'pathItems';

    public const GET = 'get';
    public const PUT = 'put';
    public const POST = 'post';
    public const DELETE = 'delete';
    public const OPTIONS = 'options';
    public const HEAD = 'head';
    public const PATCH = 'patch';
    public const TRACE = 'trace';

    public const TYPE = 'type';
    public const TYPE_OBJECT = 'object';
    public const TYPE_ARRAY = 'array';
    public const TYPE_STRING = 'string';
    public const TYPE_INTEGER = 'integer';
    public const TYPE_NUMBER = 'number';
    public const TYPE_BOOLEAN = 'boolean';
    public const TYPE_NULL = 'null';
    public const REF = '$ref';
    public const SCHEMA_DIALECT = '$schema';
    public const ID = '$id';
    public const FORMAT = 'format';
    public const PROPERTIES = 'properties';
    public const REQUIRED = 'required';
    public const ITEMS = 'items';
    public const ADDITIONAL_PROPERTIES = 'additionalProperties';
    public const PROPERTY_NAMES = 'propertyNames';
    public const ALL_OF = 'allOf';
    public const ANY_OF = 'anyOf';
    public const ONE_OF = 'oneOf';
    public const NOT = 'not';
    public const IF = 'if';
    public const THEN = 'then';
    public const ELSE = 'else';
    public const NULLABLE = 'nullable';
    public const ENUM = 'enum';
    public const CONST = 'const';
    public const DEFAULT = 'default';
    public const EXAMPLE = 'example';
    public const EXAMPLES = 'examples';
    public const TITLE = 'title';
    public const DESCRIPTION = 'description';
    public const DEPRECATED = 'deprecated';
    public const READ_ONLY = 'readOnly';
    public const WRITE_ONLY = 'writeOnly';
    public const MINIMUM = 'minimum';
    public const MAXIMUM = 'maximum';
    public const EXCLUSIVE_MINIMUM = 'exclusiveMinimum';
    public const EXCLUSIVE_MAXIMUM = 'exclusiveMaximum';
    public const MULTIPLE_OF = 'multipleOf';
    public const MIN_LENGTH = 'minLength';
    public const MAX_LENGTH = 'maxLength';
    public const PATTERN = 'pattern';
    public const MIN_ITEMS = 'minItems';
    public const MAX_ITEMS = 'maxItems';
    public const UNIQUE_ITEMS = 'uniqueItems';
    public const MIN_PROPERTIES = 'minProperties';
    public const MAX_PROPERTIES = 'maxProperties';
    public const DISCRIMINATOR = 'discriminator';

    public const SUMMARY = 'summary';
    public const OPERATION_ID = 'operationId';
    public const TAGS = 'tags';
    public const REQUEST_BODY = 'requestBody';
    public const CONTENT = 'content';
    public const HEADERS = 'headers';
    public const SECURITY = 'security';
    public const CALLBACKS = 'callbacks';
    public const EXTERNAL_DOCS = 'externalDocs';
    public const IN = 'in';
    public const NAME = 'name';
    public const STYLE = 'style';
    public const EXPLODE = 'explode';
    public const ALLOW_RESERVED = 'allowReserved';
    public const ENCODING = 'encoding';
    public const LINKS = 'links';
    public const SCHEMA = 'schema';
}
