<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;
use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Generator\Context\ApiGroupContext;
use MaxBeckers\OpenApiGenerator\Generator\Context\OperationContext;
use MaxBeckers\OpenApiGenerator\Generator\Context\ParameterContext;
use MaxBeckers\OpenApiGenerator\Generator\Context\SecuritySchemeContext;
use MaxBeckers\OpenApiGenerator\Generator\Context\WebhookGroupContext;
use MaxBeckers\OpenApiGenerator\Generator\Context\WebhookOperationContext;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Spec\Operation;
use MaxBeckers\OpenApiGenerator\Spec\Parameter;
use MaxBeckers\OpenApiGenerator\Spec\Response;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use InvalidArgumentException;

/**
 * Builds ApiGroupContext objects from an OpenApiSpec.
 *
 * Groups operations by the first tag; untagged operations go into 'Default'.
 */
readonly class OperationContextBuilder
{
    private ResponseRepresentationRules $responseRepresentation;

    public function __construct(
        private GeneratorConfig $config,
        private NamingStrategy $naming,
        private SchemaResolver $resolver,
    ) {
        $this->responseRepresentation = new ResponseRepresentationRules($config->jsonResponseMediaTypes);
    }

    /**
     * @return ApiGroupContext[]
     */
    public function build(OpenApiSpec $spec): array
    {
        $groups = [];   // tag → ['operations' => OperationContext[]]
        $isClient = $this->config->generationTarget === GenerationTarget::Client;
        $securitySchemes = $isClient && $this->config->generateSecuritySchemes
            ? $this->buildSecuritySchemes($spec->components)
            : [];
        $apiTags = [];
        foreach ($spec->paths as $pathItem) {
            foreach ($pathItem->getOperations() as $operation) {
                $tag = $operation->tags[0] ?? 'Default';
                $apiTags[$tag] = $tag;
            }
        }
        $apiGroupNames = $this->naming->apiGroupNames(array_values($apiTags));

        foreach ($spec->paths as $path => $pathItem) {
            foreach ($pathItem->getOperations() as $httpMethod => $operation) {
                $tag = $operation->tags[0] ?? 'Default';
                $opCtx = $this->buildOperationContext(
                    $path,
                    $httpMethod,
                    $operation,
                    $spec->components,
                    $securitySchemes === [] ? null : $this->resolveSecurity($operation, $spec->security, $securitySchemes),
                );
                foreach ($groups[$tag] ?? [] as $existingOperation) {
                    if ($existingOperation->operationId === $opCtx->operationId) {
                        throw new InvalidArgumentException(sprintf(
                            'Operations "%s" and "%s" in tag "%s" both normalize to PHP method "%s".',
                            $existingOperation->operationId,
                            $opCtx->operationId,
                            $tag,
                            $opCtx->operationId,
                        ));
                    }
                }
                $groups[$tag][] = $opCtx;
            }
        }

        $apiNamespace = $this->resolveApiNamespace();
        $result = [];

        foreach ($groups as $tag => $operations) {
            $className = $apiGroupNames[$tag];
            $imports = new ImportManager($apiNamespace);
            $interfaceImports = new ImportManager($apiNamespace);
            $groupSchemes = [];
            if ($this->config->typedResponses) {
                $imports->add($apiNamespace . '\\ApiResponse');
                $interfaceImports->add($apiNamespace . '\\ApiResponse');
            }

            // Register all return/param types with the import manager
            foreach ($operations as $op) {
                foreach ($op->security ?? [] as $alternative) {
                    foreach ($alternative as $schemeName) {
                        $groupSchemes[$schemeName] = $securitySchemes[$schemeName];
                    }
                }
                if ($isClient && ($this->config->typedErrorResponses || $op->hasErrorAlternatives())) {
                    $imports->add($apiNamespace . '\\Exception\\ApiException');
                }
                if ($isClient && $this->config->typedErrorResponses) {
                    foreach ($op->errorExceptionClasses() as $exceptionClass) {
                        $imports->add($apiNamespace . '\\Exception\\' . $exceptionClass);
                    }
                    foreach ($op->errorResponses as $status => $errorType) {
                        if ($errorType !== null && ($op->errorMediaModels[$status] ?? []) === []) {
                            $imports->add($errorType);
                        }
                    }
                }
                if ($op->requestBodyType !== null && str_contains($op->requestBodyType, '\\')) {
                    foreach (explode('|', $op->requestBodyType) as $type) {
                        if ($this->config->generationTarget === GenerationTarget::Server
                            && $this->config->frameworkTarget === FrameworkTarget::Psr15
                            && str_ends_with($type, '[]')
                        ) {
                            continue;
                        }
                        if (str_ends_with($type, '[]')) {
                            $type = substr($type, 0, -2);
                        }
                        if (str_contains($type, '\\')) {
                            $imports->add($type);
                            $interfaceImports->add($type);
                        }
                    }
                }
                if ($op->returnType !== 'void' && $op->returnType !== 'mixed') {
                    foreach ($op->returnTypes as $returnType) {
                        if (!str_contains($returnType, '\\')) {
                            continue;
                        }
                        $isArray = str_ends_with($returnType, '[]');
                        $type = $returnType;
                        while (str_ends_with($type, '[]')) {
                            $type = substr($type, 0, -2);
                        }
                        if (!$isArray || $this->config->generationTarget === GenerationTarget::Client) {
                            $imports->add($type);
                        }
                        if (!$isArray) {
                            $interfaceImports->add($type);
                        }
                    }
                }
                foreach ($op->allParams() as $param) {
                    foreach ($param->importTypes() as $importType) {
                        $imports->add($importType);
                        $interfaceImports->add($importType);
                    }
                }
            }

            $result[] = new ApiGroupContext(
                tag: $tag,
                className: $className,
                namespace: $apiNamespace,
                operations: $operations,
                imports: $imports,
                interfaceImports: $interfaceImports,
                securitySchemes: $groupSchemes,
                allSecuritySchemes: $securitySchemes,
            );
        }

        return $result;
    }

    /**
     * Build the shared provider/handler contract context for top-level webhooks.
     */
    public function buildWebhooks(OpenApiSpec $spec): ?WebhookGroupContext
    {
        if ($spec->webhooks === []) {
            return null;
        }

        $namespace = $this->resolveApiNamespace();
        $imports = new ImportManager($namespace);
        $operations = [];
        $methodNames = [];

        foreach ($spec->webhooks as $name => $pathItem) {
            foreach ($pathItem->getOperations() as $httpMethod => $operation) {
                $context = $this->buildOperationContext(
                    '/' . ltrim((string) $name, '/'),
                    $httpMethod,
                    $operation,
                    $spec->components,
                );
                $providerMethod = 'send' . ucfirst($context->operationId);
                $handlerMethod = 'handle' . ucfirst($context->operationId);
                $normalizedName = strtolower($context->operationId);
                if (isset($methodNames[$normalizedName])) {
                    throw new InvalidArgumentException(sprintf(
                        'Webhook operations "%s" and "%s" both normalize to PHP method "%s".',
                        $methodNames[$normalizedName],
                        $name,
                        $context->operationId,
                    ));
                }
                $methodNames[$normalizedName] = (string) $name;

                if ($context->requestBodyType !== null) {
                    foreach (explode('|', $context->requestBodyType) as $type) {
                        if (str_ends_with($type, '[]')) {
                            $type = substr($type, 0, -2);
                        }
                        if (str_contains($type, '\\')) {
                            $imports->add($type);
                        }
                    }
                }
                foreach ($context->returnTypes as $type) {
                    if (str_ends_with($type, '[]')) {
                        $type = substr($type, 0, -2);
                    }
                    if (str_contains($type, '\\')) {
                        $imports->add($type);
                    }
                }

                $operations[] = new WebhookOperationContext($context, $providerMethod, $handlerMethod);
            }
        }

        if ($operations === []) {
            return null;
        }

        return new WebhookGroupContext(
            namespace: $namespace,
            providerInterfaceName: $this->naming->className('WebhookProvider') . 'Interface',
            handlerInterfaceName: $this->naming->className('WebhookHandler') . 'Interface',
            operations: $operations,
            imports: $imports,
        );
    }

    // -------------------------------------------------------------------------
    // Private
    // -------------------------------------------------------------------------

    /**
     * @param list<list<string>>|null $security
     */
    private function buildOperationContext(
        string $path,
        string $httpMethod,
        Operation $operation,
        Components $components,
        ?array $security = null,
    ): OperationContext {
        $operationId = $operation->operationId !== null
            ? lcfirst($this->naming->className($operation->operationId))
            : $httpMethod . $this->naming->className(str_replace(['/', '{', '}'], '_', $path));

        [$pathParams, $queryParams, $headerParams, $cookieParams] = $this->resolveParameters(
            $operation->parameters,
            $components,
        );

        $pathParamsByWireName = [];
        foreach ($pathParams as $pathParam) {
            $pathParamsByWireName[$pathParam->wireName] = $pathParam;
        }

        $pathParts = preg_split('/\{([^}]+)}/', $path, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$path];
        $phpPath = var_export(array_shift($pathParts), true);
        while ($pathParts !== []) {
            $parameterName = (string) array_shift($pathParts);
            $literal = array_shift($pathParts) ?? '';
            $pathParam = $pathParamsByWireName[$parameterName] ?? null;
            $valueExpression = $pathParam !== null
                ? $pathParam->wireValueExpression()
                : '$' . $this->naming->propertyName($parameterName);
            $needsCast = true;
            if ($pathParam !== null && $pathParam->shortValueType() !== null && !$pathParam->isArray()) {
                $valueExpression .= $pathParam->isBooleanEnum
                    ? "->toArray() ? 'true' : 'false'"
                    : '->value';
                if ($pathParam->isBooleanEnum) {
                    $valueExpression = '(' . $valueExpression . ')';
                    $needsCast = false;
                }
            } elseif ($pathParam !== null && $pathParam->valueType === 'bool' && !$pathParam->isArray()) {
                $valueExpression = '(' . $valueExpression . " ? 'true' : 'false')";
                $needsCast = false;
            } elseif ($pathParam !== null && $pathParam->format !== null) {
                $needsCast = false;
            }
            $encoder = $pathParam !== null && $pathParam->multiSegment ? '$this->encodeMultiSegmentPath' : 'rawurlencode';
            $phpPath .= ' . ' . $encoder . '(' . ($needsCast ? '(string) ' : '') . $valueExpression . ')';
            if ($literal !== '') {
                $phpPath .= ' . ' . var_export($literal, true);
            }
        }

        [
            $requestBodyType,
            $requestBodyRequired,
            $requestBodyContentType,
            $requestBodyContentTypes,
            $requestBodyEncoding,
            $requestBodyMultipartFields,
            $requestBodyFormFields,
            $requestBodyJsonFields,
            $requestBodyMultipartAllowsAdditionalProperties,
            $requestBodyJsonAllowsAdditionalProperties,
            $requestBodyMultipartTypeCheckRequired,
            $requestBodyJsonTypeCheckRequired,
        ] = $this->resolveRequestBody(
            $operation,
            $components,
        );
        $requestSchema = $requestBodyContentType !== null
            ? ($operation->requestBody?->content[$requestBodyContentType]->schema ?? null)
            : null;
        $requestBodyAllowsNull = !$requestBodyRequired && $requestSchema !== null && $this->isNullableSchema($requestSchema, $components);
        $requestShapeSchema = $requestSchema !== null && $requestSchema->ref !== null
            ? ($components->schemas[SchemaReference::lastSegment($requestSchema->ref)] ?? null)
            : $requestSchema;
        $requestShapeTypes = $requestShapeSchema->types ?? [];
        $requestBodyRequiresJsonObject = $requestShapeSchema !== null
            && $requestShapeSchema->hasType('object')
            && array_diff($requestShapeTypes, ['object', 'null']) === [];
        $requestMediaTypeParameterName = 'requestMediaType';
        $parameterNames = array_map(
            static fn (ParameterContext $parameter): string => $parameter->name,
            [...$pathParams, ...$queryParams, ...$headerParams, ...$cookieParams],
        );
        $suffix = 2;
        while (in_array($requestMediaTypeParameterName, $parameterNames, true)) {
            $requestMediaTypeParameterName = 'requestMediaType' . $suffix++;
        }
        $multipartFilesParameterName = 'multipartFiles';
        $suffix = 2;
        while (in_array($multipartFilesParameterName, [...$parameterNames, 'body', $requestMediaTypeParameterName], true)) {
            $multipartFilesParameterName = 'multipartFiles' . $suffix++;
        }

        [$returnType, $returnsArray, $successCodes, $errorCodes, $successResponses, $successMediaResponses, $returnTypes, $returnsNullable, $errorResponses] = $this->resolveReturnType(
            $operation,
            $components,
        );
        $clientStatusMediaResponses = $this->config->generationTarget === GenerationTarget::Client
            && $this->config->generateFromArray
            && $this->responseRepresentation->supportsStatusSpecificModelStringSuccess($operation, $components)
            ? array_filter($successMediaResponses)
            : [];
        $clientArrayObjectUnionMedia = [];
        if ($this->config->generationTarget === GenerationTarget::Client && $this->config->generateFromArray) {
            foreach ($operation->responses as $status => $response) {
                if (preg_match('/^2[0-9]{2}$/', (string) $status) !== 1) {
                    continue;
                }
                foreach ($response->content as $mediaType => $media) {
                    if ($media->schema !== null
                        && $this->responseRepresentation->kind((string) $mediaType) === 'json'
                        && $this->responseRepresentation->isArrayObjectUnion($media->schema, $components)
                    ) {
                        $clientArrayObjectUnionMedia[(int) $status][
                            $this->responseRepresentation->normalize((string) $mediaType)
                        ] = true;
                    }
                }
            }
        }
        $errorMediaModels = [];
        foreach ($operation->responses as $status => $response) {
            if (preg_match('/^[45][0-9]{2}$/', (string) $status) !== 1
                || !$this->responseRepresentation->supportsTypedJsonErrorAlternatives($response, $components)
            ) {
                continue;
            }
            foreach ($response->content as $mediaType => $media) {
                if ($media->schema !== null) {
                    $errorMediaModels[(string) $status][$this->responseRepresentation->normalize($mediaType)] =
                        $this->schemaToPhpType($media->schema, $components);
                }
            }
        }
        $serverMediaAlternatives = [];
        $serverSingleJsonSuccessModels = [];
        if ($httpMethod !== 'head' && $this->config->generateToArray) {
            foreach ($operation->responses as $status => $response) {
                if (preg_match('/^2[0-9]{2}$/', (string) $status) === 1
                    && $this->responseRepresentation->supportsSingleServerJsonModel($response, $components)
                ) {
                    $representations = $this->resolveResponseMediaTypes($response, $components);
                    $type = reset($representations);
                    if ($type !== false && str_contains($type, '\\')) {
                        $serverSingleJsonSuccessModels[(int) $status] = $type;
                    }
                }
            }
            foreach ($successMediaResponses as $status => $representations) {
                if ($this->config->generationTarget === GenerationTarget::Server && $this->config->typedResponses
                    && $this->responseRepresentation->supportsServerSuccessAlternatives(
                        $operation,
                        (string) $status,
                        $components,
                        in_array($this->config->frameworkTarget, [
                            FrameworkTarget::Symfony,
                            FrameworkTarget::Laravel,
                            FrameworkTarget::Psr15,
                        ], true),
                    )
                ) {
                    $serverMediaAlternatives[(int) $status] = $representations;
                    unset($serverSingleJsonSuccessModels[(int) $status]);
                }
            }
            foreach ($operation->responses as $status => $response) {
                if ($this->config->generationTarget === GenerationTarget::Server && $this->config->typedResponses
                    && preg_match('/^[45][0-9]{2}$/', (string) $status) === 1
                    && ($this->responseRepresentation->supportsServerJsonErrorAlternatives($response, $components)
                        || $this->responseRepresentation->supportsSingleServerJsonError($response, $components))
                ) {
                    $serverMediaAlternatives[(int) $status] = $this->resolveResponseMediaTypes($response, $components);
                }
            }
        }

        return new OperationContext(
            operationId: $operationId,
            httpMethod: $httpMethod,
            path: $path,
            phpPath: $phpPath,
            pathParams: $pathParams,
            queryParams: $queryParams,
            headerParams: $headerParams,
            cookieParams: $cookieParams,
            requestBodyType: $requestBodyType,
            requestBodyRequired: $requestBodyRequired,
            returnType: $returnType,
            returnsArray: $returnsArray,
            summary: $operation->summary,
            description: $operation->description,
            deprecated: $operation->deprecated,
            tags: $operation->tags,
            successCodes: $successCodes,
            errorCodes: $errorCodes,
            operation: $operation,
            responseRepresentation: $this->responseRepresentation,
            successResponses: $successResponses,
            returnTypes: $returnTypes,
            returnsNullable: $returnsNullable,
            errorResponses: $errorResponses,
            errorMediaModels: $errorMediaModels,
            security: $security,
            returnsEnum: $this->isEnumType(str_replace('[]', '', $returnType), $components),
            requestBodyContentType: $requestBodyContentType,
            requestBodyContentTypes: $requestBodyContentTypes,
            requestMediaTypeParameterName: $requestMediaTypeParameterName,
            requestBodyEncoding: $requestBodyEncoding,
            requestBodyMultipartFields: $requestBodyMultipartFields,
            requestBodyIsEnum: $requestBodyType !== null && $this->isEnumType(str_ends_with($requestBodyType, '[]') ? substr($requestBodyType, 0, -2) : $requestBodyType, $components),
            requestBodyFormFields: $requestBodyFormFields,
            requestBodyJsonFields: $requestBodyJsonFields,
            requestBodyMultipartAllowsAdditionalProperties: $requestBodyMultipartAllowsAdditionalProperties,
            requestBodyJsonAllowsAdditionalProperties: $requestBodyJsonAllowsAdditionalProperties,
            requestBodyAllowsNull: $requestBodyAllowsNull,
            requestBodyRequiresJsonObject: $requestBodyRequiresJsonObject,
            requestBodyMultipartTypeCheckRequired: $requestBodyMultipartTypeCheckRequired,
            requestBodyJsonTypeCheckRequired: $requestBodyJsonTypeCheckRequired,
            multipartFilesParameterName: $multipartFilesParameterName,
            successMediaResponses: $successMediaResponses,
            serverMediaAlternatives: $serverMediaAlternatives,
            serverSingleJsonSuccessModels: $serverSingleJsonSuccessModels,
            clientStatusMediaResponses: $clientStatusMediaResponses,
            clientArrayObjectUnionMedia: $clientArrayObjectUnionMedia,
            unmodeledJsonObjectResponse: $this->hasUnmodeledJsonObjectSuccess($operation, $components),
        );
    }

    /**
     * Resolve the effective security requirement alternatives of an operation, limited to supported schemes.
     *
     * @param array<array<string, string[]>>|null $globalSecurity
     * @param array<string, SecuritySchemeContext> $schemes
     *
     * @return list<list<string>>|null null when the operation needs no authentication
     */
    private function resolveSecurity(Operation $operation, ?array $globalSecurity, array $schemes): ?array
    {
        $requirements = $operation->security ?? $globalSecurity ?? [];
        $alternatives = [];
        foreach ($requirements as $requirement) {
            $names = array_map('strval', array_keys($requirement));
            foreach ($names as $name) {
                if (!isset($schemes[$name])) {
                    continue 2;
                }
            }
            $alternatives[] = $names;
        }

        if ($alternatives === []) {
            return null;
        }

        return $alternatives;
    }

    /**
     * @return array<string, SecuritySchemeContext>
     */
    private function buildSecuritySchemes(Components $components): array
    {
        $schemes = [];
        foreach ($components->securitySchemes as $name => $scheme) {
            $name = (string) $name;
            $propertyName = lcfirst($this->naming->className($name));
            $httpScheme = strtolower((string) $scheme->scheme);
            $context = match (true) {
                $scheme->type === 'http' && $httpScheme === 'basic' => new SecuritySchemeContext($name, $propertyName, SecuritySchemeContext::KIND_BASIC, description: $scheme->description),
                $scheme->type === 'http' && $httpScheme === 'bearer',
                $scheme->type === 'oauth2',
                $scheme->type === 'openIdConnect' => new SecuritySchemeContext($name, $propertyName, SecuritySchemeContext::KIND_BEARER, description: $scheme->description),
                $scheme->type === 'http' && $httpScheme !== '' => new SecuritySchemeContext($name, $propertyName, SecuritySchemeContext::KIND_HTTP, httpScheme: ucfirst($httpScheme), description: $scheme->description),
                $scheme->type === 'apiKey' && in_array($scheme->in, ['header', 'query', 'cookie'], true) && (string) $scheme->name !== '' => new SecuritySchemeContext($name, $propertyName, SecuritySchemeContext::KIND_API_KEY, in: $scheme->in, parameterName: $scheme->name, description: $scheme->description),
                default => null,
            };
            if ($context !== null) {
                $schemes[$name] = $context;
            }
        }

        return $schemes;
    }

    /**
     * @param Parameter[] $parameters
     *
     * @return array{ParameterContext[], ParameterContext[], ParameterContext[], ParameterContext[]}
     */
    private function resolveParameters(array $parameters, Components $components): array
    {
        $path = [];
        $query = [];
        $header = [];
        $cookie = [];
        $baseNames = [];
        $nameCounts = [];

        foreach ($parameters as $index => $param) {
            $baseNames[$index] = lcfirst($this->naming->className($param->name));
            $nameCounts[$baseNames[$index]] = ($nameCounts[$baseNames[$index]] ?? 0) + 1;
        }

        $usedNames = [];
        foreach ($nameCounts as $name => $count) {
            if ($count === 1) {
                $usedNames[$name] = true;
            }
        }
        $parameterNames = [];

        foreach ($parameters as $index => $param) {
            $baseName = $baseNames[$index];
            $name = $baseName;
            if ($nameCounts[$baseName] > 1) {
                $location = ucfirst($param->in);
                $name = $baseName . $location;
                $suffix = 2;
                while (isset($usedNames[$name])) {
                    $name = $baseName . $location . $suffix++;
                }
            }
            $usedNames[$name] = true;
            $parameterNames[$index] = $name;

            $phpType = $param->schema !== null
                ? $this->schemaToPhpType($param->schema, $components)
                : 'string';
            $isObject = $param->schema !== null && $this->isObjectParameterSchema($param->schema, $components);
            if ($isObject && $param->schema->ref === null) {
                $phpType = 'array';
            }
            [$format, $valueType] = $param->schema !== null
                ? $this->parameterValueType($param->schema, $components)
                : [null, 'string'];

            if ($format !== null) {
                $phpType = str_ends_with($phpType, '[]') ? '\DateTimeInterface[]' : '\DateTimeInterface';
            }

            $defaultStyle = in_array($param->in, ['query', 'cookie'], true) ? 'form' : 'simple';
            $style = $param->style ?? $defaultStyle;
            $queryMapBounds = $isObject && $param->in === 'query' && $style === 'deepObject'
                && !$param->required && $param->schema->ref === null
                ? $this->queryMapBounds($param->schema, $components)
                : null;
            $nullableDeepObject = $queryMapBounds !== null
                && $this->isNullableSchema($param->schema, $components);
            $docType = $queryMapBounds !== null ? 'array<array-key, string>' : null;
            if (str_ends_with($phpType, '[]')) {
                $itemType = substr($phpType, 0, -2);
                $docType = 'list<' . (str_contains($itemType, '\\') ? '\\' . ltrim($itemType, '\\') : $itemType) . '>';
                $phpType = 'array';
            } elseif ($phpType === 'array' && $docType === null) {
                $docType = 'array<array-key, mixed>';
            }

            if (!$param->required || ($param->schema !== null && $this->isNullableSchema($param->schema, $components))) {
                if ($phpType !== 'mixed' && $phpType !== 'null'
                    && !str_starts_with($phpType, '?') && !in_array('null', explode('|', $phpType), true)
                ) {
                    $phpType = str_contains($phpType, '|') ? $phpType . '|null' : '?' . $phpType;
                }
                if ($docType !== null) {
                    $docType .= '|null';
                }
            }

            $ctx = new ParameterContext(
                name: $parameterNames[$index],
                wireName: $param->name,
                phpType: $phpType,
                required: $param->required,
                in: $param->in,
                description: $param->description,
                style: $style,
                explode: $param->explode ?? ($style === 'form'),
                docType: $docType,
                format: $format,
                valueType: $valueType,
                deprecated: $param->deprecated,
                isObject: $isObject,
                allowReserved: $param->allowReserved,
                objectFieldTypes: $isObject ? $this->parameterObjectFieldTypes($param->schema, $components) : [],
                isBooleanEnum: $this->isBooleanEnumSchema($param->schema, $components),
                queryMapBounds: $queryMapBounds,
                nullableDeepObject: $nullableDeepObject,
                unsetValueType: $nullableDeepObject ? $this->naming->modelNamespace() . '\\UnsetValue' : null,
                multiSegment: $param->in === 'path' && ($param->extensions['x-multi-segment'] ?? false) === true,
            );

            match ($param->in) {
                'path'   => $path[] = $ctx,
                'query'  => $query[] = $ctx,
                'header' => $header[] = $ctx,
                'cookie' => $cookie[] = $ctx,
                default  => null,
            };
        }

        return [$path, $query, $header, $cookie];
    }

    private function isBooleanEnumSchema(?Schema $schema, Components $components): bool
    {
        $seen = [];
        while ($schema?->ref !== null) {
            $refName = SchemaReference::lastSegment($schema->ref);
            if (isset($seen[$refName])) {
                return false;
            }

            $seen[$refName] = true;
            $schema = $components->schemas[$refName] ?? null;
        }

        if ($schema?->enum === null || $schema->enum === []) {
            return false;
        }
        foreach ($schema->enum as $value) {
            if ($value !== null && !is_bool($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{minProperties: int|null, maxProperties: int|null, minKeyLength: int|null, maxKeyLength: int|null, minValueLength: int|null, maxValueLength: int|null}|null
     */
    private function queryMapBounds(Schema $schema, Components $components): ?array
    {
        $seen = [];
        while ($schema->ref !== null) {
            $name = SchemaReference::lastSegment($schema->ref);
            if (isset($seen[$name]) || !isset($components->schemas[$name])) {
                return null;
            }
            $seen[$name] = true;
            $schema = $components->schemas[$name];
        }
        if ($schema->properties !== [] || !$schema->additionalProperties instanceof Schema
            || $schema->additionalProperties->type !== 'string'
        ) {
            return null;
        }

        return [
            'minProperties' => $schema->minProperties,
            'maxProperties' => $schema->maxProperties,
            'minKeyLength' => $schema->propertyNames?->minLength,
            'maxKeyLength' => $schema->propertyNames?->maxLength,
            'minValueLength' => $schema->additionalProperties->minLength,
            'maxValueLength' => $schema->additionalProperties->maxLength,
        ];
    }

    private function isObjectParameterSchema(Schema $schema, Components $components, int $depth = 0): bool
    {
        if ($depth >= 16) {
            return false;
        }
        if ($schema->ref !== null) {
            $target = $components->schemas[SchemaReference::lastSegment($schema->ref)] ?? null;

            return $target !== null && $this->isObjectParameterSchema($target, $components, $depth + 1);
        }

        return $schema->type === 'object'
            || in_array('object', $schema->types, true)
            || $schema->properties !== []
            || $schema->additionalProperties !== null;
    }

    /**
     * @return array<string, string>
     */
    private function parameterObjectFieldTypes(Schema $schema, Components $components, int $depth = 0): array
    {
        if ($depth >= 16) {
            return [];
        }
        if ($schema->ref !== null) {
            $target = $components->schemas[SchemaReference::lastSegment($schema->ref)] ?? null;

            return $target !== null ? $this->parameterObjectFieldTypes($target, $components, $depth + 1) : [];
        }

        $types = [];
        foreach ($schema->properties as $name => $property) {
            $propertyTypes = $property->types !== []
                ? $property->types
                : ($property->type !== null ? [$property->type] : []);
            if (in_array('array', $propertyTypes, true) || in_array('object', $propertyTypes, true)) {
                continue;
            }
            [, $types[$name]] = $this->parameterValueType($property, $components);
        }

        return $types;
    }

    /**
     * @return array{string|null, bool, string|null, list<string>, string, array<string, array{binary: bool, contentType: string|null, array?: bool, scalarArray?: bool, repeatedScalarArray?: bool, binaryChoice?: bool, repeatedBinaryChoice?: bool, maxItems?: int, binaryObjectChoice?: bool, json?: bool, jsonScalar?: bool, jsonStringObject?: bool, bracketedObject?: bool}>, array<string, array{type: string, array: bool, required?: bool}>, list<string>, bool, bool, bool, bool}
     */
    private function resolveRequestBody(Operation $operation, Components $components): array
    {
        if ($operation->requestBody === null) {
            return [null, false, null, [], 'json', [], [], [], false, false, true, true];
        }

        $contentTypes = array_map('strval', array_keys($operation->requestBody->content));
        $contentType = (string) array_key_first($operation->requestBody->content);
        $mediaType = $operation->requestBody->content[$contentType] ?? null;
        if ($mediaType === null) {
            return ['array', $operation->requestBody->required, $contentType !== '' ? $contentType : null, $contentTypes, 'json', [], [], [], false, false, true, true];
        }

        $normalizedContentType = strtolower(trim(explode(';', $contentType, 2)[0]));
        $encoding = match (true) {
            $normalizedContentType === 'application/json' || str_ends_with($normalizedContentType, '+json') => 'json',
            $normalizedContentType === 'multipart/form-data' => 'multipart',
            $normalizedContentType === 'application/x-www-form-urlencoded' => 'form',
            default => 'raw',
        };

        if ($mediaType->schema === null) {
            $type = match ($encoding) {
                'raw' => 'string',
                'json' => 'mixed',
                default => 'array',
            };

            return [$type, $operation->requestBody->required, $contentType, $contentTypes, $encoding, [], [], [], false, false, true, true];
        }

        if (count($contentTypes) === 2) {
            $normalized = array_map(fn (string $value): string => $this->responseRepresentation->normalize($value), $contentTypes);
            $jsonIndex = array_search('application/json', $normalized, true);
            $multipartIndex = array_search('multipart/form-data', $normalized, true);
            if ($jsonIndex !== false && $multipartIndex !== false
                && $operation->requestBody->content[$contentTypes[$multipartIndex]]->schema !== null
            ) {
                $jsonSchema = $operation->requestBody->content[$contentTypes[$jsonIndex]]->schema;
                $mediaType = $operation->requestBody->content[$contentTypes[$multipartIndex]];
                $encoding = $jsonSchema?->ref !== $mediaType->schema->ref ? 'json-multipart-distinct' : 'json-multipart';
            } elseif (($sdpIndex = array_search('application/sdp', $normalized, true)) !== false
                && $multipartIndex !== false
                && $operation->requestBody->content[$contentTypes[$multipartIndex]]->schema !== null
            ) {
                $encoding = 'raw-multipart';
                $mediaType = $operation->requestBody->content[$contentTypes[$multipartIndex]];
            }
        }

        $multipartAllowsAdditionalProperties = false;
        $jsonAllowsAdditionalProperties = false;
        $multipartTypeCheckRequired = true;
        $jsonTypeCheckRequired = true;
        if ($encoding === 'json-multipart-distinct' && isset($jsonSchema) && $mediaType->schema !== null) {
            $multipartAllowsAdditionalProperties = $this->schemaAllowsAdditionalProperties($mediaType->schema, $components);
            $jsonAllowsAdditionalProperties = $this->schemaAllowsAdditionalProperties($jsonSchema, $components);
            $multipartTypeCheckRequired = !$this->isSchemaAssignableTo($jsonSchema, $mediaType->schema, $components);
            $jsonTypeCheckRequired = !$this->isSchemaAssignableTo($mediaType->schema, $jsonSchema, $components);
        }

        $type = $this->schemaToPhpType($mediaType->schema, $components);
        if ($encoding === 'raw-multipart') {
            $type .= '|string';
        } elseif ($encoding === 'json-multipart-distinct' && isset($jsonSchema)) {
            $type .= '|' . $this->schemaToPhpType($jsonSchema, $components);
        }
        $multipartFields = [];
        $formFields = [];
        $jsonFields = [];
        $multipartSchemas = [];
        $multipartUnion = false;
        $multipartProperties = [];
        if ($encoding === 'json-multipart-distinct' && isset($jsonSchema) && $jsonSchema->ref !== null) {
            $jsonTarget = $components->schemas[SchemaReference::lastSegment($jsonSchema->ref)] ?? null;
            $jsonFields = $jsonTarget !== null ? array_keys($jsonTarget->properties) : [];
        }
        if (in_array($encoding, ['form', 'multipart', 'json-multipart', 'json-multipart-distinct', 'raw-multipart'], true)) {
            $multipartSchemas = $this->multipartObjectSchemas($mediaType->schema, $components);
            $multipartUnion = count($multipartSchemas) > 1;
            foreach ($multipartSchemas as $multipartSchema) {
                foreach ($multipartSchema->properties as $name => $property) {
                    $multipartProperties[$name] ??= $property;
                }
            }
        }
        if (in_array($encoding, ['multipart', 'json-multipart', 'json-multipart-distinct', 'raw-multipart'], true)) {
            foreach ($multipartProperties as $name => $property) {
                $allowAnyOfBinaryChoice = $this->config->generationTarget === GenerationTarget::Client
                    || ($this->config->frameworkTarget === FrameworkTarget::Psr15
                            || (in_array($this->config->frameworkTarget, [FrameworkTarget::Symfony, FrameworkTarget::Laravel], true)
                                && $this->config->symfonyRawMultipart));
                $isBinaryChoice = $this->isBinaryFileChoice($property, $allowAnyOfBinaryChoice);
                $supportsMultipartObjectChoice = $this->config->generationTarget === GenerationTarget::Client
                    || in_array($this->config->frameworkTarget, [
                            FrameworkTarget::Symfony,
                            FrameworkTarget::Laravel,
                            FrameworkTarget::Psr15,
                        ], true);
                $isBinaryObjectChoice = $supportsMultipartObjectChoice
                    && $this->isBinaryObjectChoice($property, $components);
                $isBinaryArray = $property->type === 'array' && $property->items !== null
                    && $this->isBinaryRequestSchema($property->items, $components);
                $isBinary = $isBinaryChoice || $isBinaryObjectChoice || $isBinaryArray || $this->isBinaryRequestSchema($property, $components);
                $jsonStringObject = $this->config->assumeJsonMultipartNullableUnions
                    && ($mediaType->encoding[$name] ?? []) === []
                    && $this->isNullableMultipartStringObjectUnion($property, $components);
                $resolvedProperty = $property->ref !== null
                    ? ($components->schemas[SchemaReference::lastSegment($property->ref)] ?? $property)
                    : $property;
                $nullableEnumReference = null;
                if (count($property->anyOf) === 2) {
                    foreach ($property->anyOf as $branch) {
                        if ($branch->ref !== null) {
                            $target = $components->schemas[SchemaReference::lastSegment($branch->ref)] ?? null;
                            if ($target?->type === 'string' && $target->enum !== null) {
                                $nullableEnumReference = $target;
                            }
                        }
                    }
                    if ($nullableEnumReference !== null
                        && count(array_filter($property->anyOf, static fn (Schema $branch): bool => $branch->type === 'null')) === 1
                    ) {
                        $resolvedProperty = clone $nullableEnumReference;
                        $resolvedProperty->nullable = true;
                    }
                }
                $fieldContentType = $mediaType->encoding[$name]['contentType'] ?? null;
                if ($this->config->assumeJsonMultipartNullableScalars
                    && ($mediaType->encoding[$name] ?? []) === []
                    && $resolvedProperty->nullable
                    && in_array($resolvedProperty->type, ['string', 'integer', 'number', 'boolean'], true)
                ) {
                    $fieldContentType = 'application/json';
                }
                $multipartFields[$name] = [
                    'binary' => $isBinary,
                    'contentType' => is_string($fieldContentType)
                        ? $fieldContentType
                        : null,
                ];
                if ($this->config->assumeBracketedMultipartObjects
                    && ($mediaType->encoding[$name] ?? []) === []
                    && $this->isBracketedMultipartObject($property, $components)
                ) {
                    $multipartFields[$name]['bracketedObject'] = true;
                }
                if ($jsonStringObject) {
                    $multipartFields[$name]['jsonStringObject'] = true;
                    $multipartFields[$name]['contentType'] = 'application/json';
                }
                if (is_string($fieldContentType) && strtolower(trim($fieldContentType)) === 'application/json'
                    && $resolvedProperty->nullable
                    && in_array($resolvedProperty->type, ['string', 'integer', 'number', 'boolean'], true)
                ) {
                    $multipartFields[$name]['jsonScalar'] = true;
                }
                if ($isBinaryArray) {
                    $multipartFields[$name]['array'] = true;
                }
                if (!$isBinaryArray && $property->type === 'array'
                    && ($property->extensions['x-php-multipart-array'] ?? null) === 'bracketed'
                ) {
                    $multipartFields[$name]['scalarArray'] = true;
                }
                if (!$isBinaryArray && $property->type === 'array'
                    && !isset($property->extensions['x-php-multipart-array'])
                    && $this->config->symfonyRawMultipart
                    && $this->config->propertyPresenceMode === PropertyPresenceMode::Sentinel
                    && (($this->config->generationTarget === GenerationTarget::Server
                            && in_array($this->config->frameworkTarget, [FrameworkTarget::Symfony, FrameworkTarget::Laravel], true))
                        || $this->config->generationTarget === GenerationTarget::Client)
                ) {
                    $multipartFields[$name]['repeatedScalarArray'] = true;
                }
                if ($isBinaryChoice) {
                    $multipartFields[$name]['binaryChoice'] = true;
                    if ($property->anyOf !== []) {
                        $multipartFields[$name]['repeatedBinaryChoice'] = true;
                        foreach ($property->anyOf as $branch) {
                            if ($branch->type === 'array' && $branch->maxItems !== null) {
                                $multipartFields[$name]['maxItems'] = $branch->maxItems;
                            }
                        }
                    }
                }
                if ($isBinaryObjectChoice) {
                    $multipartFields[$name]['binaryObjectChoice'] = true;
                }
                if ($resolvedProperty->type === 'object') {
                    $multipartFields[$name]['json'] = true;
                }
            }
        }
        if (in_array($encoding, ['form', 'multipart', 'json-multipart', 'json-multipart-distinct', 'raw-multipart'], true)) {
            foreach ($multipartProperties as $name => $property) {
                $isArray = $property->type === 'array';
                $valueSchema = $isArray ? $property->items : $property;
                $valueType = $valueSchema->type ?? 'string';
                if ($valueSchema?->ref !== null) {
                    $refName = SchemaReference::lastSegment($valueSchema->ref);
                    $referencedSchema = $components->schemas[$refName] ?? null;
                    if ($referencedSchema?->enum !== null) {
                        $enumValues = array_values(array_filter($referencedSchema->enum, static fn (mixed $value): bool => $value !== null));
                        $valueType = $enumValues !== [] && is_int($enumValues[0]) ? 'int' : 'string';
                    } else {
                        $valueType = $referencedSchema->type ?? 'string';
                    }
                } elseif ($valueSchema?->enum !== null) {
                    $enumValues = array_values(array_filter($valueSchema->enum, static fn (mixed $value): bool => $value !== null));
                    $valueType = $enumValues !== [] && is_int($enumValues[0]) ? 'int' : $valueType;
                }
                $formFields[$name] = [
                    'type' => match ($valueType) {
                        'int', 'integer' => 'int',
                        'number' => 'float',
                        'boolean' => 'bool',
                        default => 'string',
                    },
                    'array' => $isArray,
                ];
                if (in_array($encoding, ['multipart', 'json-multipart', 'json-multipart-distinct', 'raw-multipart'], true)) {
                    $referencedProperty = $property->ref !== null
                        ? ($components->schemas[SchemaReference::lastSegment($property->ref)] ?? null)
                        : null;
                    $isRequired = !$multipartUnion && in_array($name, $multipartSchemas[0]->required, true);
                    $formFields[$name]['required'] = $isRequired
                        && !$property->readOnly && ($referencedProperty === null || !$referencedProperty->readOnly);
                    if (($multipartFields[$name]['binaryChoice'] ?? false) === true) {
                        $formFields[$name]['type'] = 'binary-choice';
                    } elseif (($multipartFields[$name]['bracketedObject'] ?? false) === true) {
                        $formFields[$name]['type'] = 'bracketed-object';
                    } elseif (($multipartFields[$name]['binaryObjectChoice'] ?? false) === true) {
                        $formFields[$name]['type'] = 'binary-object-choice';
                    } elseif ($valueType === 'object') {
                        $formFields[$name]['type'] = 'json-object';
                    } elseif (($multipartFields[$name]['jsonStringObject'] ?? false) === true) {
                        $formFields[$name]['type'] = 'json-string-object';
                    } elseif (($multipartFields[$name]['jsonScalar'] ?? false) === true) {
                        $formFields[$name]['type'] = 'json-' . $formFields[$name]['type'];
                    } elseif ($isArray && $valueSchema !== null && $this->isBinaryRequestSchema($valueSchema, $components)) {
                        $formFields[$name]['type'] = 'binary-array';
                    }
                }
            }
        }

        return [
            $type,
            $operation->requestBody->required,
            $contentType,
            $contentTypes,
            $encoding,
            $multipartFields,
            $formFields,
            $jsonFields,
            $multipartAllowsAdditionalProperties,
            $jsonAllowsAdditionalProperties,
            $multipartTypeCheckRequired,
            $jsonTypeCheckRequired,
        ];
    }

    private function isSchemaAssignableTo(Schema $candidate, Schema $target, Components $components): bool
    {
        $candidateName = $this->componentSchemaName($candidate);
        $targetName = $this->componentSchemaName($target);
        if ($candidateName === null || $targetName === null) {
            return false;
        }

        return $this->isGeneratedSchemaAssignableTo($candidateName, $targetName, $components);
    }

    /**
     * @param array<string, true> $visited
     */
    private function isGeneratedSchemaAssignableTo(
        string $candidateName,
        string $targetName,
        Components $components,
        array $visited = [],
    ): bool {
        if ($candidateName === $targetName) {
            return true;
        }
        if (isset($visited[$candidateName])) {
            return false;
        }
        $visited[$candidateName] = true;
        $candidate = $components->schemas[$candidateName] ?? null;
        if ($candidate === null) {
            return false;
        }

        $parents = array_values(array_filter(
            $candidate->allOf,
            static fn (Schema $member): bool => $member->ref !== null,
        ));
        if (count($parents) === 1) {
            $parentName = SchemaReference::lastSegment($parents[0]->ref);
            if ($parentName === $targetName
                || $this->isGeneratedSchemaAssignableTo($parentName, $targetName, $components, $visited)
            ) {
                return true;
            }
        }

        $target = $components->schemas[$targetName] ?? null;
        if ($target?->discriminator === null || $this->isDiscriminatorWrapperRoot($targetName, $target, $components)) {
            return false;
        }

        return in_array($candidateName, $this->discriminatorChildSchemaNames($target), true);
    }

    private function componentSchemaName(Schema $schema): ?string
    {
        if ($schema->ref === null || !SchemaReference::isComponentSchema($schema->ref)) {
            return null;
        }

        return SchemaReference::lastSegment($schema->ref);
    }

    /**
     * @return list<string>
     */
    private function discriminatorChildSchemaNames(Schema $schema): array
    {
        $names = [];
        $mapping = $schema->discriminator === null ? [] : $schema->discriminator->mapping;
        foreach ($mapping as $target) {
            if (SchemaReference::isComponentSchema($target)) {
                $names[] = SchemaReference::lastSegment($target);
            }
        }
        if ($names === []) {
            foreach ([...$schema->oneOf, ...$schema->anyOf] as $member) {
                $name = $member->ref === null ? null : $this->componentSchemaName($member);
                if ($name !== null) {
                    $names[] = $name;
                }
            }
        }

        return array_values(array_unique($names));
    }

    private function isDiscriminatorWrapperRoot(string $rootName, Schema $root, Components $components): bool
    {
        $children = $this->discriminatorChildSchemaNames($root);
        if ($root->discriminator === null || $root->properties !== [] || $root->allOf !== [] || $children === []) {
            return false;
        }

        foreach ($components->schemas as $schema) {
            foreach ([...$schema->allOf, ...$schema->oneOf, ...$schema->anyOf] as $member) {
                if ($member->ref !== null && SchemaReference::lastSegment($member->ref) === $rootName) {
                    return false;
                }
            }
        }

        foreach ($root->oneOf !== [] ? $root->oneOf : $root->anyOf as $member) {
            $memberName = $this->componentSchemaName($member);
            if ($memberName === null || $this->resolver->getKind($memberName) !== SchemaKind::Object) {
                return false;
            }
        }

        foreach ($children as $childName) {
            $child = $components->schemas[$childName] ?? null;
            if ($child === null) {
                continue;
            }
            $parents = array_filter(
                $child->allOf,
                static fn (Schema $member): bool => $member->ref !== null,
            );
            if (count($parents) === 1) {
                return true;
            }
            foreach ($components->schemas as $otherRootName => $otherRoot) {
                if ($otherRootName !== $rootName
                    && in_array($childName, $this->discriminatorChildSchemaNames($otherRoot), true)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function schemaAllowsAdditionalProperties(Schema $schema, Components $components): bool
    {
        $visited = [];
        while ($schema->ref !== null) {
            if (isset($visited[$schema->ref])) {
                return false;
            }
            $visited[$schema->ref] = true;
            $target = $components->schemas[SchemaReference::lastSegment($schema->ref)] ?? null;
            if ($target === null) {
                return false;
            }
            $schema = $target;
        }

        return $schema->type === 'object'
            && ($schema->additionalProperties === null || $schema->additionalProperties === true);
    }

    /**
     * @return list<Schema>
     */
    private function multipartObjectSchemas(Schema $schema, Components $components): array
    {
        while ($schema->ref !== null) {
            $target = $components->schemas[SchemaReference::lastSegment($schema->ref)] ?? null;
            if ($target === null) {
                return [];
            }
            $schema = $target;
        }

        if ($schema->oneOf === []) {
            return [$schema];
        }

        $schemas = [];
        foreach ($schema->oneOf as $branch) {
            if ($branch->ref === null) {
                return [];
            }
            $target = $components->schemas[SchemaReference::lastSegment($branch->ref)] ?? null;
            if ($target === null) {
                return [];
            }
            $schemas[] = $target;
        }

        return $schemas;
    }

    /** @param array<string, true> $seen */
    private function isBinaryRequestSchema(Schema $schema, Components $components, array $seen = []): bool
    {
        if ($schema->type === 'string' && $schema->format === 'binary') {
            return true;
        }
        if ($schema->ref === null) {
            return false;
        }

        $refName = SchemaReference::lastSegment($schema->ref);
        if (isset($seen[$refName]) || !isset($components->schemas[$refName])) {
            return false;
        }
        $seen[$refName] = true;

        return $this->isBinaryRequestSchema($components->schemas[$refName], $components, $seen);
    }

    private function isBracketedMultipartObject(Schema $schema, Components $components): bool
    {
        $object = $this->nullableMultipartObject($schema, $components);
        if ($object === null || count($object->properties) !== 2
            || ($object->properties['model']->type ?? null) !== 'string'
            || !isset($object->properties['reasoning'])
        ) {
            return false;
        }
        $reasoning = $this->nullableMultipartObject($object->properties['reasoning'], $components);
        if ($reasoning === null || count($reasoning->properties) !== 1 || !isset($reasoning->properties['effort'])) {
            return false;
        }
        $branches = $reasoning->properties['effort']->oneOf;
        if (count($branches) !== 1 || $branches[0]->ref === null) {
            return false;
        }
        $enum = $components->schemas[SchemaReference::lastSegment($branches[0]->ref)] ?? null;

        return $enum?->type === 'string' && $enum->enum !== null;
    }

    private function nullableMultipartObject(Schema $schema, Components $components): ?Schema
    {
        if (count($schema->anyOf) !== 2) {
            return null;
        }
        $object = null;
        $null = 0;
        foreach ($schema->anyOf as $branch) {
            if ($branch->type === 'null') {
                ++$null;
            } elseif ($branch->ref !== null) {
                $object = $components->schemas[SchemaReference::lastSegment($branch->ref)] ?? null;
            }
        }

        return $null === 1 && $object?->type === 'object' ? $object : null;
    }

    private function isNullableMultipartStringObjectUnion(Schema $schema, Components $components): bool
    {
        if (count($schema->anyOf) !== 2) {
            return false;
        }
        $null = 0;
        $union = null;
        foreach ($schema->anyOf as $branch) {
            if ($branch->type === 'null') {
                ++$null;
            } elseif (count($branch->anyOf) === 2) {
                $union = $branch;
            }
        }
        if ($null !== 1 || $union === null) {
            return false;
        }
        $hasString = false;
        $hasObject = false;
        foreach ($union->anyOf as $branch) {
            if ($branch->type === 'string' && $branch->enum !== null) {
                $hasString = true;
            } elseif ($branch->ref !== null) {
                $target = $components->schemas[SchemaReference::lastSegment($branch->ref)] ?? null;
                $hasObject = $target?->type === 'object';
            }
        }

        return $hasString && $hasObject;
    }

    private function isBinaryFileChoice(Schema $schema, bool $allowAnyOf = false): bool
    {
        $branches = $schema->oneOf !== [] ? $schema->oneOf : ($allowAnyOf ? $schema->anyOf : []);
        if ($schema->ref !== null || $branches === []
            || ($schema->oneOf !== [] && $schema->anyOf !== [])
            || $schema->type !== null || $schema->types !== [] || $schema->nullable
            || count($branches) !== 2
        ) {
            return false;
        }

        $hasSingleFile = false;
        $hasFileList = false;
        foreach ($branches as $branch) {
            if ($branch->ref !== null || $branch->nullable || $branch->oneOf !== [] || $branch->anyOf !== []) {
                return false;
            }
            if ($branch->type === 'string' && $branch->format === 'binary') {
                $hasSingleFile = true;
                continue;
            }
            if ($branch->type === 'array' && $branch->items !== null
                && $branch->items->type === 'string' && $branch->items->format === 'binary'
                && $branch->minItems === null && !$branch->uniqueItems
            ) {
                $hasFileList = true;
                continue;
            }

            return false;
        }

        return $hasSingleFile && $hasFileList;
    }

    private function isBinaryObjectChoice(Schema $schema, Components $components): bool
    {
        if ($schema->ref !== null || $schema->oneOf === [] || $schema->anyOf !== []
            || $schema->type !== null || $schema->types !== [] || $schema->nullable
            || count($schema->oneOf) !== 2
        ) {
            return false;
        }

        $hasBinary = false;
        $hasObject = false;
        foreach ($schema->oneOf as $branch) {
            if ($branch->nullable) {
                return false;
            }
            if ($branch->type === 'string' && $branch->format === 'binary'
                && $branch->ref === null && $branch->oneOf === [] && $branch->anyOf === []
            ) {
                $hasBinary = true;
                continue;
            }
            if ($branch->ref === null || $branch->oneOf !== [] || $branch->anyOf !== []) {
                return false;
            }

            $target = $components->schemas[SchemaReference::lastSegment($branch->ref)] ?? null;
            if ($target?->type !== 'object' || $target->oneOf !== [] || $target->anyOf !== [] || $target->allOf !== []
                || $target->nullable || $target->additionalProperties instanceof Schema
            ) {
                return false;
            }
            $hasObject = true;
        }

        return $hasBinary && $hasObject;
    }

    /**
     * @return array{string, bool, string[], string[], array<string, string|null>, array<string, array<string, string>>, string[], bool, array<string, string|null>}
     *     [returnType, returnsArray, successCodes, errorCodes, successResponses, successMediaResponses, returnTypes, returnsNullable, errorResponses]
     */
    private function resolveReturnType(Operation $operation, Components $components): array
    {
        $successCodes = [];
        $errorCodes = [];
        $successResponses = [];
        $successMediaResponses = [];
        $errorResponses = [];
        $nullableSuccessPayload = false;

        foreach ($operation->responses as $statusCode => $response) {
            $code = (string) $statusCode;
            $isSuccess = $code !== 'default'
                && (int) $code >= 200 && (int) $code < 300;

            if ($isSuccess) {
                $successCodes[] = $code;
                $successResponses[$code] = $this->resolveResponseType($response, $components);
                $successMediaResponses[$code] = $this->resolveResponseMediaTypes($response, $components);
                foreach ($response->content as $mediaType) {
                    $nullableSuccessPayload = $nullableSuccessPayload
                        || ($mediaType->schema !== null && $this->isNullableSchema($mediaType->schema, $components));
                }
            } else {
                $errorCodes[] = $code;
                $errorType = $this->resolveJsonResponseType($response, $components);
                $errorResponses[$code] = $errorType !== null && str_contains($errorType, '\\') && !str_ends_with($errorType, '[]')
                    ? $errorType
                    : null;
            }
        }

        // Without explicit 2xx responses, the `default` response describes successful responses too.
        if ($successResponses === [] && isset($operation->responses['default'])) {
            unset($errorResponses['default']);
            $response = $operation->responses['default'];
            $successResponses['default'] = $this->resolveResponseType($response, $components);
            $successMediaResponses['default'] = $this->resolveResponseMediaTypes($response, $components);
            foreach ($response->content as $mediaType) {
                $nullableSuccessPayload = $nullableSuccessPayload
                    || ($mediaType->schema !== null && $this->isNullableSchema($mediaType->schema, $components));
            }
        }

        $mediaTypes = [];
        foreach ($successMediaResponses as $representations) {
            array_push($mediaTypes, ...array_values($representations));
        }
        $uniqueTypes = array_values(array_unique(array_filter(
            [...array_values($successResponses), ...$mediaTypes],
            static fn (?string $type): bool => $type !== null,
        )));
        $returnsNullable = $uniqueTypes !== []
            && (in_array(null, $successResponses, true) || $nullableSuccessPayload);
        $returnsArray = false;
        $discriminatedModelArray = $this->supportsDiscriminatedModelArraySuccess($operation, $successResponses, $successMediaResponses, $components);

        if (empty($uniqueTypes)) {
            $returnType = 'void';
        } elseif (count($uniqueTypes) === 1) {
            $returnType = $uniqueTypes[0];
            $returnsArray = str_ends_with($returnType, '[]');
        } elseif ($discriminatedModelArray) {
            $returnType = 'array';
            $returnsArray = true;
        } else {
            $allModels = array_filter(
                $uniqueTypes,
                static fn (string $type): bool => str_contains($type, '\\') && !str_ends_with($type, '[]'),
            );
            // Distinct model types become a union hydrated by status code; anything else stays mixed.
            if ((count($allModels) === count($uniqueTypes) && count($uniqueTypes) <= 4)
                || (count($allModels) === 1 && count($uniqueTypes) === 2 && in_array('string', $uniqueTypes, true))
            ) {
                $returnType = implode('|', $uniqueTypes);
            } else {
                $returnType = 'mixed';
                $uniqueTypes = [];
                $returnsNullable = false;
            }
        }

        return [
            $returnType,
            $returnsArray,
            $successCodes,
            $errorCodes,
            $successResponses,
            $successMediaResponses,
            $uniqueTypes,
            $returnsNullable,
            $errorResponses,
        ];
    }

    /**
     * @param array<string, string|null> $successResponses
     * @param array<string, array<string, string>> $successMediaResponses
     */
    private function supportsDiscriminatedModelArraySuccess(
        Operation $operation,
        array $successResponses,
        array $successMediaResponses,
        Components $components,
    ): bool {
        if ($this->config->generationTarget !== GenerationTarget::Client || !$this->config->generateFromArray
            || count($successResponses) !== 1
        ) {
            return false;
        }

        $status = (string) array_key_first($successResponses);
        $response = $operation->responses[$status] ?? null;
        $representations = $successMediaResponses[$status] ?? [];
        if ($response === null || count($representations) < 2
            || count(array_unique(array_values($representations))) < 2
            || array_filter($representations, static fn (string $type): bool => !str_ends_with($type, '[]')) !== []
        ) {
            return false;
        }

        return $this->responseRepresentation->supportsClientSuccessModelAlternatives($response, $components);
    }

    /**
     * @return array<string, string>
     */
    private function resolveResponseMediaTypes(Response $response, Components $components): array
    {
        $representations = [];
        foreach ($response->content as $contentType => $mediaType) {
            $schema = $mediaType->schema;
            if ($this->responseRepresentation->kind((string) $contentType) === 'stream') {
                $type = 'stream';
            } elseif ($schema !== null) {
                $type = $this->responseRepresentation->isOpenJsonObject($schema)
                    ? 'object'
                    : $this->schemaToPhpType($schema, $components);
            } elseif ($this->responseRepresentation->kind((string) $contentType) !== 'json') {
                $type = 'string';
            } else {
                continue;
            }
            if ($type === 'mixed' && ($schema === null
                || !$this->isUnmodeledJsonObjectSchema($schema, (string) $contentType, $components))
            ) {
                continue;
            }
            $representations[$this->responseRepresentation->normalize((string) $contentType)] = $type;
        }

        return $representations;
    }

    private function resolveResponseType(Response $response, Components $components): ?string
    {
        foreach ($response->content as $contentType => $mediaType) {
            $schema = $mediaType->schema;
            if ($schema !== null) {
                $type = $this->schemaToPhpType($schema, $components);

                return $type === 'mixed'
                    && !$this->isUnmodeledJsonObjectSchema($schema, $contentType, $components)
                    ? null
                    : $type;
            }
            if ($this->responseRepresentation->kind($contentType) !== 'json') {
                return 'string';
            }
        }

        return null;
    }

    private function hasUnmodeledJsonObjectSuccess(Operation $operation, Components $components): bool
    {
        if (!$this->supportsUnmodeledJsonObjectResponses()) {
            return false;
        }

        $hasExplicitSuccess = false;
        foreach ($operation->responses as $status => $response) {
            if (preg_match('/^2[0-9]{2}$/', (string) $status) === 1) {
                $hasExplicitSuccess = true;
                foreach ($response->content as $contentType => $mediaType) {
                    $schema = $mediaType->schema;
                    if ($schema !== null
                        && $this->isUnmodeledJsonObjectSchema($schema, (string) $contentType, $components)
                    ) {
                        return true;
                    }
                }
            }
        }

        if (!$hasExplicitSuccess && isset($operation->responses['default'])) {
            foreach ($operation->responses['default']->content as $contentType => $mediaType) {
                $schema = $mediaType->schema;
                if ($schema !== null
                    && $this->isUnmodeledJsonObjectSchema($schema, (string) $contentType, $components)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function supportsUnmodeledJsonObjectResponses(): bool
    {
        if (!$this->config->typedResponses) {
            return false;
        }

        return $this->config->generationTarget === GenerationTarget::Client
            || in_array($this->config->frameworkTarget, [
                FrameworkTarget::Symfony,
                FrameworkTarget::Laravel,
                FrameworkTarget::Psr15,
            ], true);
    }

    private function isUnmodeledJsonObjectSchema(Schema $schema, string $contentType, Components $components): bool
    {
        return $this->supportsUnmodeledJsonObjectResponses()
            && $this->responseRepresentation->kind($contentType) === 'json'
            && $schema->type === 'object'
            && $this->schemaToPhpType($schema, $components) === 'mixed';
    }

    private function resolveJsonResponseType(Response $response, Components $components): ?string
    {
        foreach ($response->content as $contentType => $mediaType) {
            if ($mediaType->schema !== null && $this->responseRepresentation->kind($contentType) === 'json') {
                $type = $this->schemaToPhpType($mediaType->schema, $components);

                return $type === 'mixed' ? null : $type;
            }
        }

        return null;
    }

    /**
     * Resolve the scalar (item) value type of a parameter schema.
     *
     * @return array{string|null, string} [format ('date'|'date-time'|null), valueType]
     */
    private function parameterValueType(Schema $schema, Components $components): array
    {
        if ($schema->ref !== null) {
            $refName = SchemaReference::lastSegment($schema->ref);
            $kind = $this->resolver->getKind($refName);
            if ($kind === SchemaKind::Enum) {
                return [null, $this->naming->modelNamespace() . '\\' . $this->naming->generatedSchemaName($refName, $kind)];
            }
            $target = $components->schemas[$refName] ?? null;

            return $target !== null ? $this->parameterValueType($target, $components) : [null, 'string'];
        }

        if ($schema->type === 'array') {
            return $schema->items !== null ? $this->parameterValueType($schema->items, $components) : [null, 'string'];
        }

        if ($schema->type === 'string' && in_array($schema->format, ['date', 'date-time'], true)) {
            return [$schema->format, $schema->format];
        }

        $types = $schema->types !== []
            ? array_values(array_filter($schema->types, static fn (string $type): bool => $type !== 'null'))
            : ($schema->type !== null ? [$schema->type] : []);
        if (count($types) > 1) {
            $valueTypes = array_map(static fn (string $type): string => match ($type) {
                'integer' => 'int',
                'number' => 'float',
                'boolean' => 'bool',
                'array', 'object' => 'array',
                default => 'string',
            }, $types);

            return [null, implode('|', array_values(array_unique($valueTypes)))];
        }

        return [null, match ($schema->type) {
            'integer' => 'int',
            'number'  => 'float',
            'boolean' => 'bool',
            default   => 'string',
        }];
    }

    private function schemaToPhpType(Schema $schema, Components $components): string
    {
        if ($schema->ref !== null) {
            $refName = SchemaReference::lastSegment($schema->ref);
            $kind = $this->resolver->getKind($refName);

            // Alias schemas are not generated as classes — follow through to the
            // underlying type (e.g. `Pets` is `type: array, items: Pet`).
            if ($kind === SchemaKind::Alias) {
                $aliasSchema = $components->schemas[$refName] ?? null;
                if ($aliasSchema !== null) {
                    return $this->schemaToPhpType($aliasSchema, $components);
                }
            }

            $modelNs = $this->naming->modelNamespace();

            return $modelNs . '\\' . $this->naming->generatedSchemaName($refName, $kind);
        }

        $types = $schema->types !== []
            ? array_values(array_filter($schema->types, static fn (string $type): bool => $type !== 'null'))
            : ($schema->type !== null ? [$schema->type] : []);
        if (count($types) > 1) {
            $phpTypes = array_map(static fn (string $type): string => match ($type) {
                'integer' => 'int',
                'number' => 'float',
                'boolean' => 'bool',
                'array', 'object' => 'array',
                'null' => 'null',
                default => 'string',
            }, $types);

            return implode('|', array_values(array_unique($phpTypes)));
        }

        if ($schema->type === 'array') {
            if ($schema->items !== null) {
                return $this->schemaToPhpType($schema->items, $components) . '[]';
            }

            return 'array';
        }

        return match ($schema->type) {
            'integer' => 'int',
            'number'  => 'float',
            'boolean' => 'bool',
            'string'  => 'string',
            'null'    => 'null',
            default   => 'mixed',
        };
    }

    private function isNullableSchema(Schema $schema, Components $components): bool
    {
        if ($schema->nullable) {
            return true;
        }

        if ($schema->ref === null) {
            return false;
        }

        $target = $components->schemas[SchemaReference::lastSegment($schema->ref)] ?? null;

        return $target !== null && $target->nullable;
    }

    private function isEnumType(string $type, Components $components): bool
    {
        if (!str_contains($type, '\\')) {
            return false;
        }

        $shortName = substr($type, (int) strrpos($type, '\\') + 1);
        foreach ($components->schemas as $name => $schema) {
            if ($this->resolver->getKind((string) $name) === SchemaKind::Enum
                && $this->naming->generatedSchemaName((string) $name, SchemaKind::Enum) === $shortName
            ) {
                return true;
            }
        }

        return false;
    }

    private function resolveApiNamespace(): string
    {
        if ($this->config->apiNamespace !== '') {
            return $this->config->apiNamespace;
        }

        // Default: modelNamespace parent + '\Api'
        $parts = explode('\\', rtrim($this->config->modelNamespace, '\\'));
        array_pop($parts);

        return implode('\\', $parts) . '\\Api';
    }

}
