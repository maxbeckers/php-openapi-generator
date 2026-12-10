<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use InvalidArgumentException;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\Discriminator;
use MaxBeckers\OpenApiGenerator\Spec\Info;
use MaxBeckers\OpenApiGenerator\Spec\MediaType;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Spec\Operation;
use MaxBeckers\OpenApiGenerator\Spec\Parameter;
use MaxBeckers\OpenApiGenerator\Spec\PathItem;
use MaxBeckers\OpenApiGenerator\Spec\RequestBody;
use MaxBeckers\OpenApiGenerator\Spec\Response;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;
use MaxBeckers\OpenApiGenerator\Spec\SecurityScheme;
use MaxBeckers\OpenApiGenerator\Spec\Server;
use MaxBeckers\OpenApiGenerator\Spec\Tag;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\StructureValidator;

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

        if ($allowNullableObjectIntersection && preg_match('/^3\.[12]\.\d+$/', (string) ($raw[OpenApi::OPENAPI] ?? '')) === 1) {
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
        $spec->openapi = (string) ($data[OpenApi::OPENAPI] ?? '');
        $this->supportsOpenApi30Nullable = preg_match('/^3\.0\.\d+$/', $spec->openapi) === 1;
        $spec->info = $this->loadInfo($data[OpenApi::INFO] ?? []);
        $spec->servers = $this->loadServers($data[OpenApi::SERVERS] ?? []);
        $supportsOpenApi32 = preg_match('/^3\.2\.\d+$/', $spec->openapi) === 1;
        $spec->tags = $this->loadTags($data[OpenApi::TAGS] ?? [], $supportsOpenApi32);
        $spec->security = $data[OpenApi::SECURITY] ?? [];
        $spec->extensions = $this->extractExtensions($data);

        $spec->components = $this->loadComponents($data[OpenApi::COMPONENTS] ?? []);

        foreach ($data[OpenApi::PATHS] ?? [] as $path => $pathData) {
            if (!is_array($pathData)) {
                continue;
            }
            $spec->paths[(string) $path] = $this->loadPathItem($pathData, $spec->components, $supportsOpenApi32);
        }

        foreach ($data[OpenApi::WEBHOOKS] ?? [] as $name => $pathData) {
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
        $info->title = (string) ($data[OpenApi::TITLE] ?? '');
        $info->version = (string) ($data['version'] ?? '');
        $info->description = isset($data[OpenApi::DESCRIPTION]) ? (string) $data[OpenApi::DESCRIPTION] : null;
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
            $server->description = isset($item[OpenApi::DESCRIPTION]) ? (string) $item[OpenApi::DESCRIPTION] : null;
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
            $tag->name = (string) ($item[OpenApi::NAME] ?? '');
            $tag->description = isset($item[OpenApi::DESCRIPTION]) ? (string) $item[OpenApi::DESCRIPTION] : null;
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

        foreach ($data[OpenApi::SCHEMAS] ?? [] as $name => $schemaData) {
            if (!is_array($schemaData)) {
                continue;
            }
            $components->schemas[(string) $name] = $this->loadSchema($schemaData);
        }

        foreach ($data[OpenApi::REQUEST_BODIES] ?? [] as $name => $rbData) {
            if (!is_array($rbData)) {
                continue;
            }
            $components->requestBodies[(string) $name] = $this->loadRequestBody($rbData);
        }

        foreach ($data[OpenApi::RESPONSES] ?? [] as $name => $respData) {
            if (!is_array($respData)) {
                continue;
            }
            $components->responses[(string) $name] = $this->loadResponse($respData);
        }

        foreach ($data[OpenApi::PARAMETERS] ?? [] as $name => $paramData) {
            if (!is_array($paramData)) {
                continue;
            }
            $components->parameters[(string) $name] = $this->loadParameter($paramData);
        }

        foreach ($data[OpenApi::SECURITY_SCHEMES] ?? [] as $name => $ssData) {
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

        if (isset($data[OpenApi::DISCRIMINATOR]) && is_array($data[OpenApi::DISCRIMINATOR])) {
            $schema->discriminator = $this->loadDiscriminator($data[OpenApi::DISCRIMINATOR]);
        }

        $schema->extensions = $this->extractExtensions($data);

        return $schema;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function loadSchemaMetadata(array $data, Schema $schema): void
    {
        if (isset($data[OpenApi::REF])) {
            $schema->ref = (string) $data[OpenApi::REF];
        }
        $schema->description = isset($data[OpenApi::DESCRIPTION]) ? (string) $data[OpenApi::DESCRIPTION] : null;
        $schema->deprecated = (bool) ($data[OpenApi::DEPRECATED] ?? false);
        $schema->readOnly = (bool) ($data[OpenApi::READ_ONLY] ?? false);
        $schema->writeOnly = (bool) ($data[OpenApi::WRITE_ONLY] ?? false);
        $schema->format = isset($data[OpenApi::FORMAT]) ? (string) $data[OpenApi::FORMAT] : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function loadSchemaScalarKeywords(array $data, Schema $schema): void
    {
        $rawType = $data[OpenApi::TYPE] ?? null;
        if (is_array($rawType)) {
            $types = array_values(array_filter($rawType, static fn (mixed $type): bool => is_string($type)));
            $nonNull = array_values(array_filter($types, static fn (string $type): bool => $type !== 'null'));
            $schema->types = $types;
            $schema->type = count($nonNull) === 1 ? $nonNull[0] : null;
            $schema->nullable = in_array('null', $types, true);
        } else {
            $schema->type = $rawType !== null ? (string) $rawType : null;
            $schema->types = $schema->type !== null && $schema->type !== 'null' ? [$schema->type] : [];
            $schema->nullable = $this->supportsOpenApi30Nullable && (bool) ($data[OpenApi::NULLABLE] ?? false);
        }

        if (array_key_exists(OpenApi::DEFAULT, $data)) {
            $schema->default = $data[OpenApi::DEFAULT];
            $schema->hasDefault = true;
        }

        if (array_key_exists(OpenApi::CONST, $data)) {
            $schema->const = $data[OpenApi::CONST];
            $schema->hasConst = true;
            $schema->enum = [$data[OpenApi::CONST]];
            if ($schema->type === null) {
                $schema->type = match (gettype($data[OpenApi::CONST])) {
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

        $schema->example = $data[OpenApi::EXAMPLE] ?? null;
        if (isset($data[OpenApi::ENUM]) && is_array($data[OpenApi::ENUM])) {
            $schema->enum = $data[OpenApi::ENUM];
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
        $schema->minLength = isset($data[OpenApi::MIN_LENGTH]) ? (int) $data[OpenApi::MIN_LENGTH] : null;
        $schema->maxLength = isset($data[OpenApi::MAX_LENGTH]) ? (int) $data[OpenApi::MAX_LENGTH] : null;
        $schema->pattern = isset($data[OpenApi::PATTERN]) ? (string) $data[OpenApi::PATTERN] : null;
        $schema->patterns = $schema->pattern !== null ? [$schema->pattern] : [];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function loadSchemaNumericConstraints(array $data, Schema $schema): void
    {
        $schema->minimum = isset($data[OpenApi::MINIMUM]) ? $data[OpenApi::MINIMUM] + 0 : null;
        $schema->maximum = isset($data[OpenApi::MAXIMUM]) ? $data[OpenApi::MAXIMUM] + 0 : null;
        $schema->multipleOf = isset($data[OpenApi::MULTIPLE_OF]) ? $data[OpenApi::MULTIPLE_OF] + 0 : null;

        if (isset($data[OpenApi::EXCLUSIVE_MINIMUM])) {
            if (is_bool($data[OpenApi::EXCLUSIVE_MINIMUM])) {
                $schema->exclusiveMinimum = $data[OpenApi::EXCLUSIVE_MINIMUM];
            } else {
                $schema->exclusiveMinimum = true;
                $schema->minimum = $data[OpenApi::EXCLUSIVE_MINIMUM] + 0;
            }
        }
        if (isset($data[OpenApi::EXCLUSIVE_MAXIMUM])) {
            if (is_bool($data[OpenApi::EXCLUSIVE_MAXIMUM])) {
                $schema->exclusiveMaximum = $data[OpenApi::EXCLUSIVE_MAXIMUM];
            } else {
                $schema->exclusiveMaximum = true;
                $schema->maximum = $data[OpenApi::EXCLUSIVE_MAXIMUM] + 0;
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function loadSchemaObjectKeywords(array $data, Schema $schema): void
    {
        if (isset($data[OpenApi::PROPERTIES]) && is_array($data[OpenApi::PROPERTIES])) {
            foreach ($data[OpenApi::PROPERTIES] as $propName => $propData) {
                if (is_array($propData)) {
                    $schema->properties[(string) $propName] = $this->loadSchema($propData);
                }
            }
        }

        if (isset($data[OpenApi::REQUIRED]) && is_array($data[OpenApi::REQUIRED])) {
            $schema->required = array_map('strval', $data[OpenApi::REQUIRED]);
        }
        $schema->minProperties = isset($data[OpenApi::MIN_PROPERTIES]) ? (int) $data[OpenApi::MIN_PROPERTIES] : null;
        $schema->maxProperties = isset($data[OpenApi::MAX_PROPERTIES]) ? (int) $data[OpenApi::MAX_PROPERTIES] : null;
        if (isset($data[OpenApi::PROPERTY_NAMES]) && is_array($data[OpenApi::PROPERTY_NAMES])) {
            $schema->propertyNames = $this->loadSchema($data[OpenApi::PROPERTY_NAMES]);
        }

        if (isset($data[OpenApi::ADDITIONAL_PROPERTIES])) {
            if (is_bool($data[OpenApi::ADDITIONAL_PROPERTIES])) {
                $schema->additionalProperties = $data[OpenApi::ADDITIONAL_PROPERTIES];
            } elseif (is_array($data[OpenApi::ADDITIONAL_PROPERTIES])) {
                $schema->additionalProperties = $this->loadSchema($data[OpenApi::ADDITIONAL_PROPERTIES]);
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function loadSchemaArrayKeywords(array $data, Schema $schema): void
    {
        if (isset($data[OpenApi::ITEMS]) && is_array($data[OpenApi::ITEMS])) {
            $schema->items = $this->loadSchema($data[OpenApi::ITEMS]);
        }
        $schema->minItems = isset($data[OpenApi::MIN_ITEMS]) ? (int) $data[OpenApi::MIN_ITEMS] : null;
        $schema->maxItems = isset($data[OpenApi::MAX_ITEMS]) ? (int) $data[OpenApi::MAX_ITEMS] : null;
        $schema->uniqueItems = (bool) ($data[OpenApi::UNIQUE_ITEMS] ?? false);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function loadSchemaCompositionKeywords(array $data, Schema $schema): void
    {
        foreach ($data[OpenApi::ALL_OF] ?? [] as $sub) {
            if (is_array($sub)) {
                $schema->allOf[] = $this->loadSchema($sub);
            }
        }
        foreach ($data[OpenApi::ONE_OF] ?? [] as $sub) {
            if (is_array($sub)) {
                $schema->oneOf[] = $this->loadSchema($sub);
            }
        }
        foreach ($data[OpenApi::ANY_OF] ?? [] as $sub) {
            if (is_array($sub)) {
                $schema->anyOf[] = $this->loadSchema($sub);
            }
        }
        if (isset($data[OpenApi::NOT]) && is_array($data[OpenApi::NOT])) {
            $schema->not = $this->loadSchema($data[OpenApi::NOT]);
        }

        foreach ([OpenApi::IF, OpenApi::THEN, OpenApi::ELSE] as $keyword) {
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
        $item->summary = isset($data[OpenApi::SUMMARY]) ? (string) $data[OpenApi::SUMMARY] : null;
        $item->description = isset($data[OpenApi::DESCRIPTION]) ? (string) $data[OpenApi::DESCRIPTION] : null;
        $item->extensions = $this->extractExtensions($data);

        foreach ($data[OpenApi::PARAMETERS] ?? [] as $paramData) {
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
        $op->operationId = isset($data[OpenApi::OPERATION_ID]) ? (string) $data[OpenApi::OPERATION_ID] : null;
        $op->summary = isset($data[OpenApi::SUMMARY]) ? (string) $data[OpenApi::SUMMARY] : null;
        $op->description = isset($data[OpenApi::DESCRIPTION]) ? (string) $data[OpenApi::DESCRIPTION] : null;
        $op->deprecated = (bool) ($data[OpenApi::DEPRECATED] ?? false);
        $op->tags = isset($data[OpenApi::TAGS]) && is_array($data[OpenApi::TAGS])
            ? array_map('strval', $data[OpenApi::TAGS])
            : [];
        $op->security = array_key_exists(OpenApi::SECURITY, $data) && is_array($data[OpenApi::SECURITY]) ? $data[OpenApi::SECURITY] : null;
        $op->extensions = $this->extractExtensions($data);

        foreach ($data[OpenApi::PARAMETERS] ?? [] as $paramData) {
            if (is_array($paramData)) {
                $op->parameters[] = $this->loadParameterOrRef($paramData, $components);
            }
        }

        if (isset($data[OpenApi::REQUEST_BODY]) && is_array($data[OpenApi::REQUEST_BODY])) {
            $op->requestBody = $this->loadRequestBodyOrRef($data[OpenApi::REQUEST_BODY], $components);
        }

        foreach ($data[OpenApi::RESPONSES] ?? [] as $statusCode => $respData) {
            if (is_array($respData)) {
                $op->responses[(string) $statusCode] = $this->loadResponseOrRef($respData, $components);
            }
        }

        return $op;
    }

    /** @param array<string, mixed> $data */
    private function loadParameterOrRef(array $data, Components $components): Parameter
    {
        if (isset($data[OpenApi::REF])) {
            $name = SchemaReference::lastSegment($data[OpenApi::REF]);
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
        $param->name = (string) ($data[OpenApi::NAME] ?? '');
        $param->in = (string) ($data[OpenApi::IN] ?? '');
        $param->required = (bool) ($data[OpenApi::REQUIRED] ?? ($param->in === 'path'));
        $param->description = isset($data[OpenApi::DESCRIPTION]) ? (string) $data[OpenApi::DESCRIPTION] : null;
        $param->deprecated = (bool) ($data[OpenApi::DEPRECATED] ?? false);
        $param->style = isset($data[OpenApi::STYLE]) ? (string) $data[OpenApi::STYLE] : null;
        $param->explode = isset($data[OpenApi::EXPLODE]) ? (bool) $data[OpenApi::EXPLODE] : null;
        $param->allowReserved = (bool) ($data[OpenApi::ALLOW_RESERVED] ?? false);
        $param->extensions = $this->extractExtensions($data);

        if (isset($data[OpenApi::SCHEMA]) && is_array($data[OpenApi::SCHEMA])) {
            $param->schema = $this->loadSchema($data[OpenApi::SCHEMA]);
        }

        return $param;
    }

    /** @param array<string, mixed> $data */
    private function loadRequestBodyOrRef(array $data, Components $components): RequestBody
    {
        if (isset($data[OpenApi::REF])) {
            $name = SchemaReference::lastSegment($data[OpenApi::REF]);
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
        $rb->description = isset($data[OpenApi::DESCRIPTION]) ? (string) $data[OpenApi::DESCRIPTION] : null;
        $rb->required = (bool) ($data[OpenApi::REQUIRED] ?? false);
        $rb->extensions = $this->extractExtensions($data);

        foreach ($data[OpenApi::CONTENT] ?? [] as $contentType => $mediaData) {
            if (is_array($mediaData)) {
                $rb->content[(string) $contentType] = $this->loadMediaType($mediaData);
            }
        }

        return $rb;
    }

    /** @param array<string, mixed> $data */
    private function loadResponseOrRef(array $data, Components $components): Response
    {
        if (isset($data[OpenApi::REF])) {
            $name = SchemaReference::lastSegment($data[OpenApi::REF]);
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
        $resp->description = (string) ($data[OpenApi::DESCRIPTION] ?? '');
        $resp->extensions = $this->extractExtensions($data);
        $resp->headers = is_array($data[OpenApi::HEADERS] ?? null) ? $data[OpenApi::HEADERS] : [];

        foreach ($data[OpenApi::CONTENT] ?? [] as $contentType => $mediaData) {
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

        foreach ($data[OpenApi::ENCODING] ?? [] as $property => $encoding) {
            if (is_array($encoding)) {
                $mt->encoding[(string) $property] = $encoding;
            }
        }

        if (isset($data[OpenApi::SCHEMA]) && is_array($data[OpenApi::SCHEMA])) {
            $mt->schema = $this->loadSchema($data[OpenApi::SCHEMA]);
        }

        return $mt;
    }

    /** @param array<string, mixed> $data */
    private function loadSecurityScheme(array $data): SecurityScheme
    {
        $ss = new SecurityScheme();
        $ss->type = (string) ($data[OpenApi::TYPE] ?? '');
        $ss->description = isset($data[OpenApi::DESCRIPTION]) ? (string) $data[OpenApi::DESCRIPTION] : null;
        $ss->name = isset($data[OpenApi::NAME]) ? (string) $data[OpenApi::NAME] : null;
        $ss->in = isset($data[OpenApi::IN]) ? (string) $data[OpenApi::IN] : null;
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
