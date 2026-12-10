<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\Discriminator;
use MaxBeckers\OpenApiGenerator\Spec\Info;
use MaxBeckers\OpenApiGenerator\Spec\MediaType;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Spec\Operation;
use MaxBeckers\OpenApiGenerator\Spec\Parameter;
use MaxBeckers\OpenApiGenerator\Spec\PathItem;
use MaxBeckers\OpenApiGenerator\Spec\RequestBody;
use MaxBeckers\OpenApiGenerator\Spec\Response;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SecurityScheme;
use MaxBeckers\OpenApiGenerator\Spec\Server;
use MaxBeckers\OpenApiGenerator\Spec\Tag;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\StructureValidator;
use InvalidArgumentException;

class OpenApiLoader
{
    private ?LocalReferenceResolver $inspectedResolver = null;
    private readonly SchemaNormalizerPipeline $schemaNormalizerPipeline;

    /** @var array<string, mixed> */
    private array $inspectedDocument = [];

    private bool $supportsOpenApi30Nullable = true;

    public function __construct(
        private readonly ?LocalReferenceResolver $referenceResolver = null,
        ?SchemaNormalizerPipeline $schemaNormalizerPipeline = null,
    ) {
        $this->schemaNormalizerPipeline = $schemaNormalizerPipeline ?? new SchemaNormalizerPipeline();
    }

    /**
     * Load an OpenAPI spec from a file path (YAML or JSON).
     */
    public function loadFile(string $path): OpenApiSpec
    {
        $raw = ($this->referenceResolver ?? new LocalReferenceResolver())->resolve($path);

        return $this->load($raw);
    }

    public function inspectFile(string $path, DiagnosticBag $diagnostics, bool $allowNullableObjectIntersection = false): ?OpenApiSpec
    {
        $resolver = $this->referenceResolver ?? new LocalReferenceResolver();
        $this->inspectedResolver = $resolver;
        $this->inspectedDocument = [];
        try {
            $raw = $resolver->resolveWithDiagnostics($path, $diagnostics);
        } catch (ReferenceResolutionException | InvalidArgumentException $exception) {
            $diagnostics->add(new Diagnostic(
                'document.unreadable',
                Diagnostic::ERROR,
                '',
                $exception->getMessage(),
                'Provide a readable YAML or JSON OpenAPI document.',
                $path,
            ));

            return null;
        }
        $resolver->annotateBundleDiagnostics($diagnostics);
        if ($diagnostics->hasErrors()) {
            return null;
        }
        (new StructureValidator())->validate($raw, $diagnostics, $path, $resolver->sourceLocation(...));
        $resolver->annotateBundleDiagnostics($diagnostics);
        if ($diagnostics->hasErrors()) {
            return null;
        }

        if ($allowNullableObjectIntersection && preg_match('/^3\.[12]\.\d+$/', (string) ($raw['openapi'] ?? '')) === 1) {
            (new NullableObjectIntersectionCompatibility())->normalize($raw);
        }
        $this->inspectedDocument = $raw;

        return $this->load($raw);
    }

    /** @return array<string, mixed> */
    public function inspectedDocument(): array
    {
        return $this->inspectedDocument;
    }

    /** @return array{?string, string} */
    public function sourceLocation(string $pointer): array
    {
        return $this->inspectedResolver?->sourceLocation($pointer) ?? [null, $pointer];
    }

    public function annotateBundleDiagnostics(DiagnosticBag $diagnostics): void
    {
        $this->inspectedResolver?->annotateBundleDiagnostics($diagnostics);
    }

    /**
     * Load an OpenAPI spec from a pre-parsed array.
     *
     * @param array<string, mixed> $data
     */
    public function load(array $data): OpenApiSpec
    {
        $spec = new OpenApiSpec();
        $spec->openapi = (string) ($data['openapi'] ?? '');
        $this->supportsOpenApi30Nullable = preg_match('/^3\.0\.\d+$/', $spec->openapi) === 1;
        $spec->info = $this->loadInfo($data['info'] ?? []);
        $spec->servers = $this->loadServers($data['servers'] ?? []);
        $supportsOpenApi32 = preg_match('/^3\.2\.\d+$/', $spec->openapi) === 1;
        $spec->tags = $this->loadTags($data['tags'] ?? [], $supportsOpenApi32);
        $spec->security = $data['security'] ?? [];
        $spec->extensions = $this->extractExtensions($data);

        $spec->components = $this->loadComponents($data['components'] ?? []);

        foreach ($data['paths'] ?? [] as $path => $pathData) {
            if (!is_array($pathData)) {
                continue;
            }
            $spec->paths[(string) $path] = $this->loadPathItem($pathData, $spec->components, $supportsOpenApi32);
        }

        foreach ($data['webhooks'] ?? [] as $name => $pathData) {
            if (!is_array($pathData)) {
                continue;
            }
            $spec->webhooks[(string) $name] = $this->loadPathItem($pathData, $spec->components, $supportsOpenApi32);
        }

        (new SchemaIntersectionResolver())->resolve($spec);

        return $spec;
    }

    /** @param array<string, mixed> $data */
    private function loadInfo(array $data): Info
    {
        $info = new Info();
        $info->title = (string) ($data['title'] ?? '');
        $info->version = (string) ($data['version'] ?? '');
        $info->description = isset($data['description']) ? (string) $data['description'] : null;
        $info->extensions = $this->extractExtensions($data);

        return $info;
    }

    /**
     * @param array<int, mixed> $data
     *
     * @return Server[]
     */
    private function loadServers(array $data): array
    {
        $servers = [];
        foreach ($data as $item) {
            if (!is_array($item)) {
                continue;
            }
            $server = new Server();
            $server->url = (string) ($item['url'] ?? '');
            $server->description = isset($item['description']) ? (string) $item['description'] : null;
            $server->extensions = $this->extractExtensions($item);
            $servers[] = $server;
        }

        return $servers;
    }

    /**
     * @param array<int, mixed> $data
     *
     * @return Tag[]
     */
    private function loadTags(array $data, bool $supportsOpenApi32): array
    {
        $tags = [];
        foreach ($data as $item) {
            if (!is_array($item)) {
                continue;
            }
            $tag = new Tag();
            $tag->name = (string) ($item['name'] ?? '');
            $tag->description = isset($item['description']) ? (string) $item['description'] : null;
            if ($supportsOpenApi32) {
                $tag->parent = isset($item['parent']) ? (string) $item['parent'] : null;
                $tag->kind = isset($item['kind']) ? (string) $item['kind'] : null;
            }
            $tag->extensions = $this->extractExtensions($item);
            $tags[] = $tag;
        }

        return $tags;
    }

    /** @param array<string, mixed> $data */
    private function loadComponents(array $data): Components
    {
        $components = new Components();
        $components->extensions = $this->extractExtensions($data);

        foreach ($data['schemas'] ?? [] as $name => $schemaData) {
            if (!is_array($schemaData)) {
                continue;
            }
            $components->schemas[(string) $name] = $this->loadSchema($schemaData);
        }

        foreach ($data['requestBodies'] ?? [] as $name => $rbData) {
            if (!is_array($rbData)) {
                continue;
            }
            $components->requestBodies[(string) $name] = $this->loadRequestBody($rbData);
        }

        foreach ($data['responses'] ?? [] as $name => $respData) {
            if (!is_array($respData)) {
                continue;
            }
            $components->responses[(string) $name] = $this->loadResponse($respData);
        }

        foreach ($data['parameters'] ?? [] as $name => $paramData) {
            if (!is_array($paramData)) {
                continue;
            }
            $components->parameters[(string) $name] = $this->loadParameter($paramData);
        }

        foreach ($data['securitySchemes'] ?? [] as $name => $ssData) {
            if (!is_array($ssData)) {
                continue;
            }
            $components->securitySchemes[(string) $name] = $this->loadSecurityScheme($ssData);
        }

        return $components;
    }

    /** @param array<string, mixed> $data */
    public function loadSchema(array $data): Schema
    {
        $data = $this->schemaNormalizerPipeline->normalize($data, !$this->supportsOpenApi30Nullable);
        $schema = new Schema();
        $schema->requiredPropertyUnion = RequiredPropertyUnion::matches($data);
        $schema->openScalarObject = OpenScalarObject::matches($data);

        $this->loadSchemaMetadata($data, $schema);
        $this->loadSchemaScalarKeywords($data, $schema);
        $this->loadSchemaStringConstraints($data, $schema);
        $this->loadSchemaNumericConstraints($data, $schema);
        $this->loadSchemaObjectKeywords($data, $schema);
        $this->loadSchemaArrayKeywords($data, $schema);
        $this->loadSchemaCompositionKeywords($data, $schema);

        if (isset($data['discriminator']) && is_array($data['discriminator'])) {
            $schema->discriminator = $this->loadDiscriminator($data['discriminator']);
        }

        $schema->extensions = $this->extractExtensions($data);

        return $schema;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function loadSchemaMetadata(array $data, Schema $schema): void
    {
        if (isset($data['$ref'])) {
            $schema->ref = (string) $data['$ref'];
        }
        $schema->description = isset($data['description']) ? (string) $data['description'] : null;
        $schema->deprecated = (bool) ($data['deprecated'] ?? false);
        $schema->readOnly = (bool) ($data['readOnly'] ?? false);
        $schema->writeOnly = (bool) ($data['writeOnly'] ?? false);
        $schema->format = isset($data['format']) ? (string) $data['format'] : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function loadSchemaScalarKeywords(array $data, Schema $schema): void
    {
        $rawType = $data['type'] ?? null;
        if (is_array($rawType)) {
            $types = array_values(array_filter($rawType, static fn (mixed $type): bool => is_string($type)));
            $nonNull = array_values(array_filter($types, static fn (string $type): bool => $type !== 'null'));
            $schema->types = $types;
            $schema->type = count($nonNull) === 1 ? $nonNull[0] : null;
            $schema->nullable = in_array('null', $types, true);
        } else {
            $schema->type = $rawType !== null ? (string) $rawType : null;
            $schema->types = $schema->type !== null && $schema->type !== 'null' ? [$schema->type] : [];
            $schema->nullable = $this->supportsOpenApi30Nullable && (bool) ($data['nullable'] ?? false);
        }

        if (array_key_exists('default', $data)) {
            $schema->default = $data['default'];
            $schema->hasDefault = true;
        }

        if (array_key_exists('const', $data)) {
            $schema->const = $data['const'];
            $schema->hasConst = true;
            $schema->enum = [$data['const']];
            if ($schema->type === null) {
                $schema->type = match (gettype($data['const'])) {
                    'boolean' => 'boolean',
                    'integer' => 'integer',
                    'double' => 'number',
                    'string' => 'string',
                    'array' => 'array',
                    'object' => 'object',
                    default => null,
                };
            }
        }

        $schema->example = $data['example'] ?? null;
        if (isset($data['enum']) && is_array($data['enum'])) {
            $schema->enum = $data['enum'];
            if (in_array(null, $schema->enum, true)) {
                $schema->nullable = true;
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function loadSchemaStringConstraints(array $data, Schema $schema): void
    {
        $schema->minLength = isset($data['minLength']) ? (int) $data['minLength'] : null;
        $schema->maxLength = isset($data['maxLength']) ? (int) $data['maxLength'] : null;
        $schema->pattern = isset($data['pattern']) ? (string) $data['pattern'] : null;
        $schema->patterns = $schema->pattern !== null ? [$schema->pattern] : [];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function loadSchemaNumericConstraints(array $data, Schema $schema): void
    {
        $schema->minimum = isset($data['minimum']) ? $data['minimum'] + 0 : null;
        $schema->maximum = isset($data['maximum']) ? $data['maximum'] + 0 : null;
        $schema->multipleOf = isset($data['multipleOf']) ? $data['multipleOf'] + 0 : null;

        if (isset($data['exclusiveMinimum'])) {
            if (is_bool($data['exclusiveMinimum'])) {
                $schema->exclusiveMinimum = $data['exclusiveMinimum'];
            } else {
                $schema->exclusiveMinimum = true;
                $schema->minimum = $data['exclusiveMinimum'] + 0;
            }
        }
        if (isset($data['exclusiveMaximum'])) {
            if (is_bool($data['exclusiveMaximum'])) {
                $schema->exclusiveMaximum = $data['exclusiveMaximum'];
            } else {
                $schema->exclusiveMaximum = true;
                $schema->maximum = $data['exclusiveMaximum'] + 0;
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function loadSchemaObjectKeywords(array $data, Schema $schema): void
    {
        if (isset($data['properties']) && is_array($data['properties'])) {
            foreach ($data['properties'] as $propName => $propData) {
                if (is_array($propData)) {
                    $schema->properties[(string) $propName] = $this->loadSchema($propData);
                }
            }
        }

        if (isset($data['required']) && is_array($data['required'])) {
            $schema->required = array_map('strval', $data['required']);
        }
        $schema->minProperties = isset($data['minProperties']) ? (int) $data['minProperties'] : null;
        $schema->maxProperties = isset($data['maxProperties']) ? (int) $data['maxProperties'] : null;
        if (isset($data['propertyNames']) && is_array($data['propertyNames'])) {
            $schema->propertyNames = $this->loadSchema($data['propertyNames']);
        }

        if (isset($data['additionalProperties'])) {
            if (is_bool($data['additionalProperties'])) {
                $schema->additionalProperties = $data['additionalProperties'];
            } elseif (is_array($data['additionalProperties'])) {
                $schema->additionalProperties = $this->loadSchema($data['additionalProperties']);
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function loadSchemaArrayKeywords(array $data, Schema $schema): void
    {
        if (isset($data['items']) && is_array($data['items'])) {
            $schema->items = $this->loadSchema($data['items']);
        }
        $schema->minItems = isset($data['minItems']) ? (int) $data['minItems'] : null;
        $schema->maxItems = isset($data['maxItems']) ? (int) $data['maxItems'] : null;
        $schema->uniqueItems = (bool) ($data['uniqueItems'] ?? false);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function loadSchemaCompositionKeywords(array $data, Schema $schema): void
    {
        foreach ($data['allOf'] ?? [] as $sub) {
            if (is_array($sub)) {
                $schema->allOf[] = $this->loadSchema($sub);
            }
        }
        foreach ($data['oneOf'] ?? [] as $sub) {
            if (is_array($sub)) {
                $schema->oneOf[] = $this->loadSchema($sub);
            }
        }
        foreach ($data['anyOf'] ?? [] as $sub) {
            if (is_array($sub)) {
                $schema->anyOf[] = $this->loadSchema($sub);
            }
        }
        if (isset($data['not']) && is_array($data['not'])) {
            $schema->not = $this->loadSchema($data['not']);
        }

        foreach (['if', 'then', 'else'] as $keyword) {
            if (isset($data[$keyword]) && is_array($data[$keyword])) {
                $schema->$keyword = $this->loadSchema($data[$keyword]);
            }
        }
    }

    /** @param array<string, mixed> $data */
    private function loadDiscriminator(array $data): Discriminator
    {
        $d = new Discriminator();
        $d->propertyName = (string) ($data['propertyName'] ?? '');
        $d->mapping = [];
        if (isset($data['mapping']) && is_array($data['mapping'])) {
            foreach ($data['mapping'] as $value => $ref) {
                $d->mapping[(string) $value] = (string) $ref;
            }
        }

        return $d;
    }

    /** @param array<string, mixed> $data */
    private function loadPathItem(array $data, Components $components, bool $supportsQuery): PathItem
    {
        $item = new PathItem();
        $item->summary = isset($data['summary']) ? (string) $data['summary'] : null;
        $item->description = isset($data['description']) ? (string) $data['description'] : null;
        $item->extensions = $this->extractExtensions($data);

        foreach ($data['parameters'] ?? [] as $paramData) {
            if (is_array($paramData)) {
                $item->parameters[] = $this->loadParameterOrRef($paramData, $components);
            }
        }

        foreach (PathItem::METHODS as $method) {
            if ($method === 'query' && !$supportsQuery) {
                continue;
            }
            if (isset($data[$method]) && is_array($data[$method])) {
                $op = $this->loadOperation($data[$method], $components);
                $op->parameters = $this->mergeParameters($item->parameters, $op->parameters);
                $item->$method = $op;
            }
        }

        return $item;
    }

    /**
     * Merge path-level parameters with operation-level parameters.
     * Operation-level parameters with the same name+in take precedence.
     *
     * @param Parameter[] $pathParams
     * @param Parameter[] $opParams
     *
     * @return Parameter[]
     */
    private function mergeParameters(array $pathParams, array $opParams): array
    {
        $merged = [];

        $opIndex = [];
        foreach ($opParams as $p) {
            $opIndex[$p->name . '|' . $p->in] = true;
        }

        foreach ($pathParams as $p) {
            if (!isset($opIndex[$p->name . '|' . $p->in])) {
                $merged[] = $p;
            }
        }

        foreach ($opParams as $p) {
            $merged[] = $p;
        }

        return $merged;
    }

    /** @param array<string, mixed> $data */
    private function loadOperation(array $data, Components $components): Operation
    {
        $op = new Operation();
        $op->operationId = isset($data['operationId']) ? (string) $data['operationId'] : null;
        $op->summary = isset($data['summary']) ? (string) $data['summary'] : null;
        $op->description = isset($data['description']) ? (string) $data['description'] : null;
        $op->deprecated = (bool) ($data['deprecated'] ?? false);
        $op->tags = isset($data['tags']) && is_array($data['tags'])
            ? array_map('strval', $data['tags'])
            : [];
        $op->security = array_key_exists('security', $data) && is_array($data['security']) ? $data['security'] : null;
        $op->extensions = $this->extractExtensions($data);

        foreach ($data['parameters'] ?? [] as $paramData) {
            if (is_array($paramData)) {
                $op->parameters[] = $this->loadParameterOrRef($paramData, $components);
            }
        }

        if (isset($data['requestBody']) && is_array($data['requestBody'])) {
            $op->requestBody = $this->loadRequestBodyOrRef($data['requestBody'], $components);
        }

        foreach ($data['responses'] ?? [] as $statusCode => $respData) {
            if (is_array($respData)) {
                $op->responses[(string) $statusCode] = $this->loadResponseOrRef($respData, $components);
            }
        }

        return $op;
    }

    /** @param array<string, mixed> $data */
    private function loadParameterOrRef(array $data, Components $components): Parameter
    {
        if (isset($data['$ref'])) {
            $name = SchemaReference::lastSegment($data['$ref']);
            if (isset($components->parameters[$name])) {
                return $components->parameters[$name];
            }
        }

        return $this->loadParameter($data);
    }

    /** @param array<string, mixed> $data */
    private function loadParameter(array $data): Parameter
    {
        $param = new Parameter();
        $param->name = (string) ($data['name'] ?? '');
        $param->in = (string) ($data['in'] ?? '');
        $param->required = (bool) ($data['required'] ?? ($param->in === 'path'));
        $param->description = isset($data['description']) ? (string) $data['description'] : null;
        $param->deprecated = (bool) ($data['deprecated'] ?? false);
        $param->style = isset($data['style']) ? (string) $data['style'] : null;
        $param->explode = isset($data['explode']) ? (bool) $data['explode'] : null;
        $param->allowReserved = (bool) ($data['allowReserved'] ?? false);
        $param->extensions = $this->extractExtensions($data);

        if (isset($data['schema']) && is_array($data['schema'])) {
            $param->schema = $this->loadSchema($data['schema']);
        }

        return $param;
    }

    /** @param array<string, mixed> $data */
    private function loadRequestBodyOrRef(array $data, Components $components): RequestBody
    {
        if (isset($data['$ref'])) {
            $name = SchemaReference::lastSegment($data['$ref']);
            if (isset($components->requestBodies[$name])) {
                return $components->requestBodies[$name];
            }
        }

        return $this->loadRequestBody($data);
    }

    /** @param array<string, mixed> $data */
    private function loadRequestBody(array $data): RequestBody
    {
        $rb = new RequestBody();
        $rb->description = isset($data['description']) ? (string) $data['description'] : null;
        $rb->required = (bool) ($data['required'] ?? false);
        $rb->extensions = $this->extractExtensions($data);

        foreach ($data['content'] ?? [] as $contentType => $mediaData) {
            if (is_array($mediaData)) {
                $rb->content[(string) $contentType] = $this->loadMediaType($mediaData);
            }
        }

        return $rb;
    }

    /** @param array<string, mixed> $data */
    private function loadResponseOrRef(array $data, Components $components): Response
    {
        if (isset($data['$ref'])) {
            $name = SchemaReference::lastSegment($data['$ref']);
            if (isset($components->responses[$name])) {
                return $components->responses[$name];
            }
        }

        return $this->loadResponse($data);
    }

    /** @param array<string, mixed> $data */
    private function loadResponse(array $data): Response
    {
        $resp = new Response();
        $resp->description = (string) ($data['description'] ?? '');
        $resp->extensions = $this->extractExtensions($data);
        $resp->headers = is_array($data['headers'] ?? null) ? $data['headers'] : [];

        foreach ($data['content'] ?? [] as $contentType => $mediaData) {
            if (is_array($mediaData)) {
                $resp->content[(string) $contentType] = $this->loadMediaType($mediaData);
            }
        }

        return $resp;
    }

    /** @param array<string, mixed> $data */
    private function loadMediaType(array $data): MediaType
    {
        $mt = new MediaType();
        $mt->extensions = $this->extractExtensions($data);

        foreach ($data['encoding'] ?? [] as $property => $encoding) {
            if (is_array($encoding)) {
                $mt->encoding[(string) $property] = $encoding;
            }
        }

        if (isset($data['schema']) && is_array($data['schema'])) {
            $mt->schema = $this->loadSchema($data['schema']);
        }

        return $mt;
    }

    /** @param array<string, mixed> $data */
    private function loadSecurityScheme(array $data): SecurityScheme
    {
        $ss = new SecurityScheme();
        $ss->type = (string) ($data['type'] ?? '');
        $ss->description = isset($data['description']) ? (string) $data['description'] : null;
        $ss->name = isset($data['name']) ? (string) $data['name'] : null;
        $ss->in = isset($data['in']) ? (string) $data['in'] : null;
        $ss->scheme = isset($data['scheme']) ? (string) $data['scheme'] : null;
        $ss->bearerFormat = isset($data['bearerFormat']) ? (string) $data['bearerFormat'] : null;
        $ss->extensions = $this->extractExtensions($data);

        return $ss;
    }


    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function extractExtensions(array $data): array
    {
        return array_filter($data, function ($key) {
            return str_starts_with($key, 'x-');
        }, ARRAY_FILTER_USE_KEY);
    }

}
