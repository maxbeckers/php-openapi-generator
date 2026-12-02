<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Generator\NamingStrategy;
use MaxBeckers\OpenApiGenerator\Generator\ResponseRepresentationRules;
use MaxBeckers\OpenApiGenerator\Loader\RequiredPropertyUnion;
use MaxBeckers\OpenApiGenerator\Loader\OpenScalarObject;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Spec\Schema;

final class PreflightValidator
{
    private bool $supportsOpenApi30Nullable = true;
    public function validateConfig(GeneratorConfig $config, DiagnosticBag $diagnostics): void
    {
        foreach (get_object_vars($config) as $option => $value) {
            if (!(new \ReflectionProperty($config, $option))->isDefault()) {
                $diagnostics->add(new Diagnostic(
                    'config.unknown-option',
                    $config->strictSpecValidation ? 'error' : 'warning',
                    '/' . $option,
                    'Unknown dynamic configuration property.',
                    'Correct the option name; dynamic properties are ignored by the generator.',
                    '(configuration)',
                ));
            }
        }
        foreach (['includeTags', 'excludeTags', 'includeOperationIds', 'excludeOperationIds', 'includePaths', 'excludePaths', 'typeMapping'] as $option) {
            foreach ($config->$option as $key => $value) {
                if (!is_string($value)) {
                    $diagnostics->add(new Diagnostic(
                        'config.type',
                        'error',
                        Diagnostic::append('/' . $option, (string) $key),
                        'Expected a string configuration entry.',
                        'Use strings for filters and type mappings.',
                        '(configuration)',
                    ));
                }
            }
        }
        foreach ($config->jsonResponseMediaTypes as $key => $type) {
            if (!$this->isValidJsonResponseMediaType($type)) {
                $diagnostics->add(new Diagnostic(
                    'config.json-response-media-type',
                    'error',
                    Diagnostic::append('/jsonResponseMediaTypes', (string) $key),
                    'Invalid custom JSON response media type.',
                    'Use a concrete media type without parameters; event streams are not JSON responses.',
                    '(configuration)',
                ));
            }
        }
        $checks = [
            'phpVersion' => preg_match('/^\d+\.\d+(?:\.\d+)?(?:[-+].*)?$/', $config->phpVersion) === 1
                && version_compare($config->phpVersion, '8.2', '>='),
            'outputDir' => trim($config->outputDir) !== '',
            'modelNamespace' => $this->validNamespace($config->modelNamespace),
            'apiNamespace' => $config->apiNamespace === '' || $this->validNamespace($config->apiNamespace),
            'contractTestOutputDir' => !$config->generateContractTests || trim($config->contractTestOutputDir) !== '',
            'contractTestNamespace' => !$config->generateContractTests || $this->validNamespace($config->contractTestNamespace),
        ];
        foreach ($checks as $option => $valid) {
            if (!$valid) {
                $diagnostics->add(new Diagnostic(
                    'config.invalid',
                    $config->strictSpecValidation ? 'error' : 'warning',
                    '/' . $option,
                    'Invalid generator configuration value.',
                    match ($option) {
                        'phpVersion' => 'Select PHP 8.2 or newer using a major.minor[.patch] version.',
                        'outputDir' => 'Choose a non-empty output directory.',
                        'contractTestOutputDir' => 'Choose a non-empty output directory for contract tests.',
                        'contractTestNamespace' => 'Use a valid PHP namespace for contract tests.',
                        default => 'Use a valid PHP namespace.',
                    },
                    '(configuration)',
                ));
            }
        }
        $hasValidationFlags = $config->validateServerRequest || $config->validateServerResponse
            || $config->validateClientRequest || $config->validateClientResponse;
        if ($hasValidationFlags && $config->validationStrategy === ValidationStrategy::None) {
            $diagnostics->add(new Diagnostic(
                'config.validation-disabled',
                $config->strictSpecValidation ? 'error' : 'warning',
                '/validationStrategy',
                'Runtime validation flags have no effect with strategy None.',
                'Select a validation strategy or disable the flags.',
                '(configuration)',
            ));
        }
        if ($hasValidationFlags && $config->validationStrategy === ValidationStrategy::LaravelValidation
            && ($config->generationTarget !== GenerationTarget::Server || $config->frameworkTarget !== FrameworkTarget::Laravel)
        ) {
            $diagnostics->add(new Diagnostic(
                'config.validation-incompatible',
                $config->strictSpecValidation || ($config->generationTarget === GenerationTarget::Server && $config->frameworkTarget === FrameworkTarget::Psr15) ? 'error' : 'warning',
                '/validationStrategy',
                'Laravel runtime validation is only wired into Laravel server controllers.',
                'Select a compatible strategy or Laravel server target.',
                '(configuration)',
            ));
        }
        if ($config->generationTarget === GenerationTarget::Server && $config->frameworkTarget === FrameworkTarget::Psr15
            && (!$config->generateFromArray || !$config->generateToArray)
        ) {
            $diagnostics->add(new Diagnostic(
                'config.psr15-mapping',
                'error',
                '/generateFromArray',
                'PSR-15 request and response mapping requires generated DTO hydration and serialization helpers.',
                'Enable generateFromArray and generateToArray.',
                '(configuration)',
            ));
        }
        if ($config->generationTarget === GenerationTarget::Client && (!$config->generateFromArray || !$config->generateToArray)) {
            $diagnostics->add(new Diagnostic(
                'config.client-mapping',
                $config->strictSpecValidation ? 'error' : 'warning',
                '/generateFromArray',
                'Client mapping requires DTO hydration and serialization helpers.',
                'Enable generateFromArray and generateToArray.',
                '(configuration)',
            ));
        }
        if ($config->propertyPresenceMode === PropertyPresenceMode::Sentinel
            && (!$config->generateConstructor || !$config->generateFromArray || !$config->generateToArray)
        ) {
            $diagnostics->add(new Diagnostic(
                'config.property-presence-mapping',
                'error',
                '/propertyPresenceMode',
                'Sentinel property presence requires generated constructors, hydration and serialization helpers.',
                'Enable generateConstructor, generateFromArray and generateToArray, or use PropertyPresenceMode::Null.',
                '(configuration)',
            ));
        }
        if ($config->propertyPresenceMode === PropertyPresenceMode::Sentinel
            && $config->validationStrategy === ValidationStrategy::SymfonyConstraints
        ) {
            $diagnostics->add(new Diagnostic(
                'config.property-presence-validation',
                'error',
                '/propertyPresenceMode',
                'Sentinel property presence is not supported with Symfony property constraints.',
                'Use NativeMethod validation or disable generated Symfony constraints.',
                '(configuration)',
            ));
        }
    }

    /**
     * @param array<string, mixed> $raw
     * @param callable(string): array{?string, string} $source
     */
    public function validateSpec(OpenApiSpec $spec, array $raw, GeneratorConfig $config, DiagnosticBag $diagnostics, callable $source): void
    {
        $responseRepresentation = new ResponseRepresentationRules($config->jsonResponseMediaTypes);
        $this->supportsOpenApi30Nullable = preg_match('/^3\.0\.\d+$/', $spec->openapi) === 1;
        $report = static function (string $code, string $pointer, string $message, string $hint, bool $blocking = false) use ($config, $diagnostics, $source): void {
            [$document, $pointer] = $source($pointer);
            $diagnostics->add(new Diagnostic($code, $blocking || $config->strictSpecValidation ? 'error' : 'warning', $pointer, $message, $hint, $document));
        };
        if (preg_match('/^3\.(0|1|2)\.\d+$/', $spec->openapi) !== 1) {
            $report('openapi.version', '/openapi', 'Only OpenAPI 3.0.x, 3.1.x and the supported subset of 3.2.x are supported.', 'Convert the document to a supported OpenAPI version.');
        }
        foreach (['title', 'version'] as $field) {
            if (($raw['info'][$field] ?? '') === '') {
                $report('openapi.required', '/info/' . $field, 'Required OpenAPI metadata is missing.', 'Provide a non-empty ' . $field . '.');
            }
        }
        if (!empty($raw['callbacks'])) {
            $report('feature.unsupported', '/callbacks', 'This generator does not generate callbacks.', 'Remove them from the generation input or implement them separately.');
        }
        $naming = new NamingStrategy($config);
        foreach ($spec->components->schemas as $name => $schema) {
            $pointer = Diagnostic::append('/components/schemas', (string) $name);
            $this->checkSchemaNames((string) $name, $schema, $pointer, $naming, $report);
            if (isset($raw['components']['schemas'][$name]) && is_array($raw['components']['schemas'][$name])) {
                $this->checkFeatures(
                    $raw['components']['schemas'][$name],
                    $pointer,
                    $report,
                    true,
                    $raw['components']['schemas'] ?? [],
                    $config->validationStrategy === ValidationStrategy::NativeMethod,
                );
            }
        }
        $this->checkUndiscriminatedUnionHydration($raw['components']['schemas'] ?? [], $config, $report);
        foreach ($raw['webhooks'] ?? [] as $name => $webhook) {
            if (is_array($webhook)) {
                $this->checkFeatures(
                    $webhook,
                    Diagnostic::append('/webhooks', (string) $name),
                    $report,
                    false,
                    $raw['components']['schemas'] ?? [],
                    $config->validationStrategy === ValidationStrategy::NativeMethod,
                );
                foreach (['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace', 'query'] as $method) {
                    if ($method === 'query' && preg_match('/^3\.2\.\d+$/', $spec->openapi) !== 1) {
                        continue;
                    }
                    $operation = $webhook[$method] ?? null;
                    if (!is_array($operation)) {
                        continue;
                    }
                    $operationPointer = Diagnostic::append(Diagnostic::append('/webhooks', (string) $name), $method);
                    $requestBody = $operation['requestBody'] ?? null;
                    $body = is_array($requestBody)
                        ? $this->nodeAt($raw, $this->referencePointer($requestBody, $operationPointer . '/requestBody'))
                        : [];
                    $hasPayload = false;
                    $hasInlineObjectPayload = false;
                    $content = $body['content'] ?? [];
                    if (!is_array($content)) {
                        $content = [];
                    }
                    foreach ($content as $mediaType) {
                        $schema = is_array($mediaType) ? ($mediaType['schema'] ?? null) : null;
                        if (!is_array($schema)) {
                            continue;
                        }
                        $hasPayload = true;
                        if (!isset($schema['$ref']) && (($schema['type'] ?? null) === 'object' || isset($schema['properties']))) {
                            $hasInlineObjectPayload = true;
                        }
                    }
                    if (!$hasPayload) {
                        $report(
                            'feature.webhook-payload',
                            $operationPointer . '/requestBody',
                            'Webhook operations without a typed request-body schema cannot generate a payload contract.',
                            'Add a request body that references a component schema or uses a supported scalar/array schema.',
                        );
                    } elseif ($hasInlineObjectPayload) {
                        $report(
                            'feature.webhook-payload',
                            $operationPointer . '/requestBody',
                            'Inline object webhook payloads are not hoisted into generated model classes.',
                            'Extract the payload schema into components/schemas and reference it.',
                        );
                    }
                }
            }
        }
        if (
            $config->generationTarget === GenerationTarget::Server
            && $config->apiNamespace === ''
            && $config->apiOutputDir === ''
            && !$config->generateContractTests
        ) {
            return;
        }
        $apiTags = [];
        foreach ($spec->paths as $pathItem) {
            foreach ($pathItem->getOperations() as $operation) {
                $tag = $operation->tags[0] ?? 'Default';
                $apiTags[$tag] = $tag;
            }
        }
        $apiGroupNames = $naming->apiGroupNames(array_values($apiTags));
        $methods = [];
        $psr15Paths = [];
        foreach ($spec->paths as $path => $item) {
            if ($config->generationTarget === GenerationTarget::Server && $config->frameworkTarget === FrameworkTarget::Psr15) {
                $normalizedPath = preg_replace('/\{[^{}]+\}/', '{}', $path);
                if ($normalizedPath !== null && isset($psr15Paths[$normalizedPath]) && $psr15Paths[$normalizedPath] !== $path) {
                    $report('route.ambiguous', Diagnostic::append('/paths', $path), 'Paths have indistinguishable templates: ' . $psr15Paths[$normalizedPath] . ' and ' . $path . '.', 'Use distinct path templates.', true);
                }
                if ($normalizedPath !== null) {
                    $psr15Paths[$normalizedPath] = $path;
                }
            }
            foreach ($item->getOperations() as $method => $operation) {
                $pointer = Diagnostic::append('/paths', $path) . '/' . $method;
                $operationRaw = $raw['paths'][$path][$method] ?? [];
                $tag = $operation->tags[0] ?? 'Default';
                $group = strtolower($apiGroupNames[$tag]);
                $name = $operation->operationId !== null
                    ? lcfirst($naming->className($operation->operationId))
                    : $method . $naming->className(str_replace(['/', '{', '}'], '_', $path));
                if ($config->generationTarget === GenerationTarget::Client && in_array(strtolower($name), [
                    '__construct', 'serializeparametervalue', 'buildquerystring', 'decodeerrorpayload',
                    'createapiexception', 'assertsuccessfulstatus', 'resolvesecurity', 'decodejsonresponse',
                    'resolverequestmediatype', 'validatequerymap', 'encodemultisegmentpath',
                    'validatenativerequestpayload', 'validatenativeresponsepayload',
                    'validatesymfonyrequestpayload', 'validatesymfonyresponsepayload',
                ], true)) {
                    $report('name.reserved-method', $pointer . '/operationId', 'PHP method "' . $name . '" is reserved by the generated client.', 'Choose a different operationId.', true);
                }
                if ($config->generationTarget === GenerationTarget::Server
                    && in_array($config->frameworkTarget, [FrameworkTarget::Symfony, FrameworkTarget::Laravel], true)
                    && (strtolower($name) === 'validatequerymap'
                        || ($config->typedResponses && in_array(strtolower($name), ['responsealternativemediatype', 'encoderesponsealternative'], true)))
                ) {
                    $report('name.reserved-method', $pointer . '/operationId', 'PHP method "' . $name . '" is reserved by the generated controller.', 'Choose a different operationId.', true);
                }
                $key = $group . '::' . strtolower($name);
                if (isset($methods[$key])) {
                    $report('name.operation-collision', $pointer . '/operationId', 'Operations at ' . $methods[$key] . ' and ' . $pointer . ' both normalize to PHP method "' . $name . '".', 'Choose a distinct operationId within the API group.', true);
                }
                $methods[$key] = $pointer;
                if ($operation->responses === []) {
                    $report('openapi.required', $pointer . '/responses', 'The operation declares no responses.', 'Declare at least one response.');
                }
                $params = [];
                $pathParams = [];
                $explodedObjectFields = [];
                foreach ($operation->parameters as $index => $parameter) {
                    $parameterPointer = $pointer . '/parameters/' . $index;
                    foreach ([
                        [$raw['paths'][$path]['parameters'] ?? [], Diagnostic::append('/paths', $path) . '/parameters'],
                        [$operationRaw['parameters'] ?? [], $pointer . '/parameters'],
                    ] as [$rawParameters, $base]) {
                        foreach ($rawParameters as $rawIndex => $rawParameter) {
                            $candidatePointer = $this->referencePointer($rawParameter, $base . '/' . $rawIndex);
                            $candidate = $this->nodeAt($raw, $candidatePointer);
                            if (($candidate['name'] ?? null) === $parameter->name && ($candidate['in'] ?? null) === $parameter->in) {
                                $parameterPointer = $candidatePointer;
                            }
                        }
                    }
                    $this->checkFeatures($this->nodeAt($raw, $parameterPointer), $parameterPointer, $report, false, $raw['components']['schemas'] ?? [], $config->validationStrategy === ValidationStrategy::NativeMethod);
                    $parameterSchema = $this->nodeAt($raw, $parameterPointer . '/schema');
                    $resolvedParameterSchema = $this->resolveParameterSchema($parameterSchema, $raw['components']['schemas'] ?? []);
                    $parameterStyle = $parameter->style ?? (in_array($parameter->in, ['query', 'cookie'], true) ? 'form' : 'simple');
                    $parameterExplode = $parameter->explode ?? ($parameterStyle === 'form');
                    if ($parameter->in === 'path' && array_key_exists('x-multi-segment', $parameter->extensions)) {
                        $multiSegment = $parameter->extensions['x-multi-segment'];
                        $suffix = strstr($path, '{' . $parameter->name . '}');
                        $suffix = $suffix === false ? '' : substr($suffix, strlen($parameter->name) + 2);
                        if (!is_bool($multiSegment) || ($multiSegment && (
                            !$parameter->required
                            || ($resolvedParameterSchema['type'] ?? null) !== 'string'
                            || isset($resolvedParameterSchema['format'])
                            || str_contains($suffix, '{')
                        ))) {
                            $report('parameter.serialization', $parameterPointer . '/x-multi-segment', 'Multi-segment parameters require a string path parameter with no subsequent path parameters.', 'Use a required, unformatted string path parameter followed only by literal path segments.', true);
                        }
                    }
                    if ($parameter->in === 'query' && $parameterStyle === 'form' && $parameterExplode
                        && $this->hasFlatObjectProperties($resolvedParameterSchema, $raw['components']['schemas'] ?? [])
                    ) {
                        $explodedObjectFields[$parameterPointer] = array_keys($resolvedParameterSchema['properties']);
                    }
                    $parameterTypes = $parameterSchema['type'] ?? null;
                    if (is_array($parameterTypes)) {
                        $nonNullTypes = array_values(array_unique(array_diff($parameterTypes, ['null'])));
                        if (count($nonNullTypes) > 1 && (in_array('array', $nonNullTypes, true) || in_array('object', $nonNullTypes, true))) {
                            $report(
                                'feature.type-union',
                                $parameterPointer . '/schema/type',
                                'Container and scalar unions cannot be distinguished reliably in HTTP parameter serialization.',
                                'Use a single parameter representation or separate the values into distinct parameters.',
                                true,
                            );
                        }
                    }
                    if (isset($params[$parameter->in][$parameter->name])) {
                        $report('name.parameter-collision', $parameterPointer, 'The operation declares the parameter "' . $parameter->name . '" more than once in "' . $parameter->in . '".', 'Declare each parameter name and location only once.', true);
                    }
                    $params[$parameter->in][$parameter->name] = true;
                    if ($parameter->name === '' || !in_array($parameter->in, ['path', 'query', 'header', 'cookie'], true)) {
                        $report('parameter.invalid', $parameterPointer, 'A parameter requires a name and a supported location.', 'Set name and in to path, query, header, or cookie.');
                    }
                    $this->validateParameterSerialization(
                        $parameter,
                        $resolvedParameterSchema,
                        $raw['components']['schemas'] ?? [],
                        $parameterPointer,
                        $report,
                    );
                    if ($parameter->in === 'path') {
                        $pathParams[$parameter->name] = true;
                        if (!$parameter->required) {
                            $report('parameter.path-required', $parameterPointer . '/required', 'Path parameters must be required.', 'Set required to true.');
                        }
                    }
                }
                $ownedQueryFields = [];
                foreach ($explodedObjectFields as $objectPointer => $fieldNames) {
                    foreach ($fieldNames as $fieldName) {
                        if (isset($params['query'][$fieldName])) {
                            $report(
                                'parameter.query-field-collision',
                                $objectPointer,
                                sprintf('Exploded object query field "%s" collides with a declared query parameter.', (string) $fieldName),
                                'Rename the object property or the colliding query parameter.',
                                true,
                            );
                        }
                        if (isset($ownedQueryFields[$fieldName])) {
                            $report(
                                'parameter.query-field-collision',
                                $objectPointer,
                                sprintf('Exploded object query parameters declare the same wire field "%s".', (string) $fieldName),
                                'Rename one of the colliding object properties.',
                                true,
                            );
                        }
                        $ownedQueryFields[$fieldName] = true;
                    }
                }
                preg_match_all('/\{([^}]+)}/', $path, $placeholders);
                foreach ($placeholders[1] as $placeholder) {
                    if (!isset($pathParams[$placeholder])) {
                        $report('parameter.path-missing', $pointer . '/parameters', 'No path parameter declares "' . $placeholder . '".', 'Declare the parameter at path or operation level.');
                    }
                }
                $requestContent = $operation->requestBody?->content ?? [];
                $requestRepresentations = [];
                foreach ($requestContent as $type => $media) {
                    $bodyPointer = $this->referencePointer($operationRaw['requestBody'] ?? [], $pointer . '/requestBody');
                    $contentPointer = Diagnostic::append($bodyPointer . '/content', $type);
                    $unsupportedRepresentation = false;
                    $unsupportedMultipartScalarArray = false;
                    $unsupportedMultipartJsonScalar = false;
                    $normalizedType = strtolower(trim(explode(';', $type, 2)[0]));
                    if (preg_match('/^[A-Za-z0-9!#$&^_.+-]+\/[A-Za-z0-9!#$&^_.+-]+(?:\s*;[^\r\n]*)?$/', $type) !== 1
                        || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $type) === 1
                    ) {
                        $report(
                            'representation.request-content-type',
                            Diagnostic::append($bodyPointer . '/content', $type),
                            'Request Content-Type is invalid.',
                            'Use a valid media type without line breaks.',
                            true,
                        );
                    }
                    $isJson = $normalizedType === 'application/json' || str_ends_with($normalizedType, '+json');
                    $isMultipart = $normalizedType === 'multipart/form-data';
                    $isFormUrlEncoded = $normalizedType === 'application/x-www-form-urlencoded';
                    $isRaw = !$isJson && !$isMultipart && !$isFormUrlEncoded;
                    $encodingKind = $isJson ? 'json'
                        : ($isMultipart ? 'multipart' : ($isFormUrlEncoded ? 'form' : 'raw'));
                    $rawMedia = $this->nodeAt($raw, $contentPointer);
                    $rawSchema = is_array($rawMedia) && is_array($rawMedia['schema'] ?? null) ? $rawMedia['schema'] : [];
                    $resolvedSchema = $this->resolveLocalSchema($rawSchema, $raw);
                    if ($isFormUrlEncoded) {
                        if (!$this->supportsFormUrlEncodedSchema($rawSchema, $raw)) {
                            $unsupportedRepresentation = true;
                        }
                        $encoding = is_array($rawMedia) && is_array($rawMedia['encoding'] ?? null) ? $rawMedia['encoding'] : [];
                        foreach ($encoding as $field => $fieldEncoding) {
                            if (!is_array($resolvedSchema['properties'][$field] ?? null)
                                || !is_array($fieldEncoding)
                                || array_diff(array_keys($fieldEncoding), ['style', 'explode', 'allowReserved']) !== []
                                || (isset($fieldEncoding['style']) && $fieldEncoding['style'] !== 'form')
                            ) {
                                $unsupportedRepresentation = true;
                                continue;
                            }
                            $property = $this->resolveLocalSchema($resolvedSchema['properties'][$field], $raw);
                            if (($property['type'] ?? null) === 'array' && ($fieldEncoding['explode'] ?? true) !== true) {
                                $unsupportedRepresentation = true;
                            }
                        }
                    }
                    if ($isRaw && $rawSchema !== [] && ($resolvedSchema['type'] ?? null) !== 'string') {
                        $unsupportedRepresentation = true;
                    }
                    $rawSchemaTypes = $resolvedSchema['type'] ?? [];
                    $rawSchemaTypes = is_array($rawSchemaTypes) ? $rawSchemaTypes : [$rawSchemaTypes];
                    if ($isRaw && (($resolvedSchema['nullable'] ?? false) === true || in_array('null', $rawSchemaTypes, true))) {
                        $unsupportedRepresentation = true;
                    }
                    if ($isMultipart) {
                        $multipartProperties = $this->multipartObjectProperties($rawSchema, $raw);
                        if ($multipartProperties === null) {
                            $unsupportedRepresentation = true;
                            $multipartProperties = [];
                        }
                        foreach ($multipartProperties as $field => $property) {
                            if (!is_array($property)) {
                                continue;
                            }
                            $multipartProperty = $this->unwrapMultipartObjectReference($property, $raw);
                            $resolvedProperty = $this->resolveLocalSchema($multipartProperty, $raw);
                            $fieldEncoding = $rawMedia['encoding'][$field] ?? [];
                            $isJsonScalar = $this->supportsNullableMultipartJsonScalar($property, $fieldEncoding)
                                && is_string($rawSchema['$ref'] ?? null)
                                && str_starts_with($rawSchema['$ref'], '#/components/schemas/')
                                && array_diff(array_keys($rawSchema), ['$ref']) === []
                                && is_string($field)
                                && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $field) === 1
                                && $config->propertyPresenceMode === PropertyPresenceMode::Sentinel
                                && $config->validationStrategy === ValidationStrategy::NativeMethod
                                && (!$this->hasMultipartJsonScalarBounds($property)
                                    || ($config->generationTarget === GenerationTarget::Client
                                        ? $config->validateClientRequest
                                        : $config->validateServerRequest))
                                && $config->generateFromArray && $config->generateToArray;
                            if ($isJsonScalar) {
                                continue;
                            }
                            $propertyTypes = $resolvedProperty['type'] ?? [];
                            $propertyTypes = is_array($propertyTypes) ? $propertyTypes : [$propertyTypes];
                            $partContentType = is_array($fieldEncoding) && is_string($fieldEncoding['contentType'] ?? null)
                                ? strtolower(trim(explode(';', $fieldEncoding['contentType'], 2)[0]))
                                : '';
                            if (($resolvedProperty['nullable'] ?? false) === true
                                || in_array('null', $propertyTypes, true)
                                || (($partContentType === 'application/json' || str_ends_with($partContentType, '+json'))
                                    && in_array($resolvedProperty['type'] ?? null, ['string', 'integer', 'number', 'boolean', 'array'], true))
                            ) {
                                $unsupportedRepresentation = true;
                                $unsupportedMultipartJsonScalar = true;
                            }
                            if ($this->isRedundantMultipartScalarUnion($resolvedProperty)) {
                                continue;
                            }
                            if ($this->supportsMultipartBinaryFileChoice($resolvedProperty)) {
                                continue;
                            }
                            $propertyType = $resolvedProperty['type'] ?? null;
                            if ($propertyType === 'object'
                                && $config->generateFromArray && $config->generateToArray
                                && (($config->validationStrategy === ValidationStrategy::NativeMethod
                                        && $config->propertyPresenceMode === PropertyPresenceMode::Sentinel
                                        && $this->supportsMultipartJsonObject($resolvedProperty))
                                    || ($config->generateConstructor
                                        && OpenScalarObject::matches($resolvedProperty)
                                        && !$this->multipartOpenObjectHasSubclass($multipartProperty, $raw)))
                            ) {
                                continue;
                            }
                            if ($propertyType === 'array') {
                                $propertyType = $this->resolveLocalSchema($resolvedProperty['items'] ?? [], $raw)['type'] ?? null;
                            }
                            if (!in_array($propertyType, ['string', 'integer', 'number', 'boolean'], true)) {
                                $unsupportedRepresentation = true;
                            }
                            if (($resolvedProperty['type'] ?? null) === 'array') {
                                $items = $this->resolveLocalSchema($resolvedProperty['items'] ?? [], $raw);
                                $bracketed = ($resolvedProperty['x-php-multipart-array'] ?? null) === 'bracketed';
                                if (($items['format'] ?? null) !== 'binary'
                                    && (($config->generationTarget === GenerationTarget::Server && !$bracketed)
                                        || (array_key_exists('x-php-multipart-array', $resolvedProperty) && !$bracketed)
                                        || ($bracketed && (
                                            ($items['nullable'] ?? false) !== false
                                            || ($resolvedProperty['nullable'] ?? false) !== false
                                            || isset($property['$ref'])
                                            || !is_string($field)
                                            || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $field) !== 1
                                            || array_key_exists('default', $resolvedProperty)
                                            || !is_int($resolvedProperty['minItems'] ?? null)
                                            || $resolvedProperty['minItems'] < 1
                                            || !$config->generateFromArray || !$config->generateToArray
                                        )))
                                ) {
                                    $unsupportedRepresentation = true;
                                    $unsupportedMultipartScalarArray = true;
                                }
                                if (($items['format'] ?? null) === 'binary'
                                    && (($items['type'] ?? null) !== 'string'
                                        || ($items['nullable'] ?? false) !== false
                                        || ($resolvedProperty['nullable'] ?? false) !== false
                                        || isset($property['$ref'])
                                        || ($resolvedProperty['x-php-multipart-array'] ?? null) !== 'bracketed'
                                        || !is_string($field)
                                        || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $field) !== 1
                                        || array_key_exists('default', $resolvedProperty)
                                        || !is_int($resolvedProperty['minItems'] ?? null)
                                        || $resolvedProperty['minItems'] < 1
                                        || !$config->generateFromArray || !$config->generateToArray)
                                ) {
                                    $unsupportedRepresentation = true;
                                }
                            }
                        }
                        $encoding = is_array($rawMedia) && is_array($rawMedia['encoding'] ?? null) ? $rawMedia['encoding'] : [];
                        foreach ($encoding as $field => $fieldEncoding) {
                            if (!array_key_exists($field, $multipartProperties)) {
                                $unsupportedRepresentation = true;
                            }
                            if (!is_array($fieldEncoding)) {
                                continue;
                            }
                            foreach (array_keys($fieldEncoding) as $encodingOption) {
                                if (!in_array($encodingOption, ['contentType', 'style', 'explode'], true)) {
                                    $unsupportedRepresentation = true;
                                }
                            }
                            if (isset($fieldEncoding['contentType'])
                                && (!is_string($fieldEncoding['contentType'])
                                    || preg_match('/^[A-Za-z0-9!#$&^_.+-]+\/[A-Za-z0-9!#$&^_.+-]+(?:\s*;[^\r\n]*)?$/', $fieldEncoding['contentType']) !== 1
                                    || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $fieldEncoding['contentType']) === 1)
                            ) {
                                $unsupportedRepresentation = true;
                            }
                            $fieldSchema = $this->resolveLocalSchema(
                                $this->unwrapMultipartObjectReference($multipartProperties[$field] ?? [], $raw),
                                $raw,
                            );
                            if (($fieldSchema['type'] ?? null) === 'object'
                                && ((isset($fieldEncoding['contentType'])
                                        && (!is_string($fieldEncoding['contentType']) || strtolower(trim($fieldEncoding['contentType'])) !== 'application/json'))
                                    || array_key_exists('style', $fieldEncoding) || array_key_exists('explode', $fieldEncoding))
                            ) {
                                $unsupportedRepresentation = true;
                            }
                            if (isset($fieldEncoding['style']) && $fieldEncoding['style'] !== 'form') {
                                $unsupportedRepresentation = true;
                            }
                            if (($fieldEncoding['explode'] ?? true) === false
                                && (($multipartProperties[$field]['type'] ?? null) === 'array')
                            ) {
                                $unsupportedRepresentation = true;
                            }
                        }
                    }
                    $requestRepresentations[] = [
                        'pointer' => $contentPointer,
                        'type' => $normalizedType,
                        'encoding' => $encodingKind,
                        'schema' => $rawSchema,
                        'resolvedSchema' => $resolvedSchema,
                        'mediaEncoding' => $rawMedia['encoding'] ?? [],
                        'unsupported' => $unsupportedRepresentation,
                    ];
                    if ($unsupportedRepresentation) {
                        $report(
                            'representation.request',
                            $contentPointer,
                            'Request content type "' . $type . '" has no generated body encoder for its schema or encoding metadata.',
                            $unsupportedMultipartJsonScalar
                                ? 'Nullable scalar parts require an inline scalar with explicit application/json encoding, a PHP-safe field name, native validation, and sentinel presence. Numeric bounds require request validation.'
                                : ($unsupportedMultipartScalarArray
                                ? 'PHP server parsing requires scalar arrays to use x-php-multipart-array: bracketed, a PHP-safe field name, and minItems of at least one; use this only if the peer supports bracketed field names.'
                                : 'Use a string raw body, a multipart object, JSON, or a form-urlencoded object of scalar fields and scalar arrays.'),
                            true,
                        );
                    }
                }
                if (count($requestRepresentations) > 1) {
                    $firstRepresentation = $requestRepresentations[0];
                    $jsonMultipart = count($requestRepresentations) === 2
                        && in_array('application/json', array_column($requestRepresentations, 'type'), true)
                        && in_array('multipart/form-data', array_column($requestRepresentations, 'type'), true)
                        && is_string($firstRepresentation['schema']['$ref'] ?? null)
                        && str_starts_with($firstRepresentation['schema']['$ref'], '#/components/schemas/')
                        && count(array_diff(array_keys($firstRepresentation['schema']), ['$ref'])) === 0
                        && ($firstRepresentation['resolvedSchema']['type'] ?? null) === 'object'
                        && ($firstRepresentation['resolvedSchema']['nullable'] ?? false) !== true
                        && !isset($this->nodeAt($raw, substr($firstRepresentation['schema']['$ref'], 1))['$ref'])
                        && !isset($firstRepresentation['resolvedSchema']['enum'])
                        && $config->generateFromArray;
                    $representationsByType = array_column($requestRepresentations, null, 'type');
                    $multipart = $representationsByType['multipart/form-data'] ?? null;
                    $json = $representationsByType['application/json'] ?? null;
                    $sdp = $representationsByType['application/sdp'] ?? null;
                    $distinctJsonMultipart = count($requestRepresentations) === 2
                        && $json !== null && $multipart !== null
                        && !$json['unsupported'] && !$multipart['unsupported']
                        && $json['schema'] !== $multipart['schema']
                        && $json['mediaEncoding'] === []
                        && $this->supportsMultipartJsonObject($json['resolvedSchema'])
                        && $this->supportsMultipartObjectUnion($multipart['schema'], $raw)
                        && $config->generateFromArray && $config->generateToArray;
                    if ($distinctJsonMultipart) {
                        foreach ([$json, $multipart] as $representation) {
                            $reference = $representation['schema']['$ref'] ?? null;
                            if (!is_string($reference)
                                || !str_starts_with($reference, '#/components/schemas/')
                                || array_diff(array_keys($representation['schema']), ['$ref']) !== []
                                || isset($this->nodeAt($raw, substr($reference, 1))['$ref'])
                            ) {
                                $distinctJsonMultipart = false;
                                break;
                            }
                            if ($representation['type'] === 'multipart/form-data') {
                                if (!$this->supportsMultipartObjectUnion($representation['schema'], $raw)) {
                                    $distinctJsonMultipart = false;
                                    break;
                                }
                                continue;
                            }
                            if (($representation['resolvedSchema']['type'] ?? null) !== 'object'
                                || ($representation['resolvedSchema']['nullable'] ?? false) !== false
                                || isset($representation['resolvedSchema']['enum'])
                                || isset($representation['resolvedSchema']['oneOf'])
                                || isset($representation['resolvedSchema']['anyOf'])
                                || isset($representation['resolvedSchema']['allOf'])
                                || array_diff(array_keys($representation['resolvedSchema']), [
                                    'type', 'properties', 'required', 'additionalProperties',
                                    'title', 'description', 'example', 'examples', 'deprecated',
                                ]) !== []
                            ) {
                                $distinctJsonMultipart = false;
                                break;
                            }
                        }
                    }
                    if ($distinctJsonMultipart) {
                        foreach ($this->multipartObjectProperties($multipart['schema'], $raw) ?? [] as $property) {
                            if (is_array($property) && (($property['readOnly'] ?? false) !== false
                                || ($this->resolveLocalSchema($property, $raw)['readOnly'] ?? false) !== false)
                            ) {
                                $distinctJsonMultipart = false;
                                break;
                            }
                        }
                    }
                    $rawMultipart = count($requestRepresentations) === 2
                        && $operation->requestBody?->required === true
                        && $multipart !== null && $sdp !== null
                        && !$multipart['unsupported'] && !$sdp['unsupported']
                        && is_string($multipart['schema']['$ref'] ?? null)
                        && str_starts_with($multipart['schema']['$ref'], '#/components/schemas/')
                        && array_diff(array_keys($multipart['schema']), ['$ref']) === []
                        && ($multipart['resolvedSchema']['type'] ?? null) === 'object'
                        && ($multipart['resolvedSchema']['nullable'] ?? false) !== true
                        && !isset($multipart['resolvedSchema']['enum'])
                        && !isset($this->nodeAt($raw, substr($multipart['schema']['$ref'], 1))['$ref'])
                        && ($sdp['schema']['type'] ?? null) === 'string'
                        && array_diff(array_keys($sdp['schema']), ['type', 'title', 'description', 'example', 'examples', 'deprecated']) === []
                        && $sdp['mediaEncoding'] === []
                        && $config->generateFromArray && $config->generateToArray;
                    $compatibleRepresentations = true;
                    foreach ($requestRepresentations as $representation) {
                        if ($representation['unsupported']
                            || (!$rawMultipart && !$distinctJsonMultipart && (
                            (!$jsonMultipart && $representation['encoding'] !== $firstRepresentation['encoding'])
                            || $representation['schema'] !== $firstRepresentation['schema']
                            || ($jsonMultipart && $representation['encoding'] === 'json' && $representation['mediaEncoding'] !== [])
                            || (!$jsonMultipart && $representation['mediaEncoding'] !== $firstRepresentation['mediaEncoding'])))
                        ) {
                            $compatibleRepresentations = false;
                            break;
                        }
                    }
                    if (!$compatibleRepresentations) {
                        $report(
                            'representation.request',
                            $this->referencePointer($operationRaw['requestBody'] ?? [], $pointer . '/requestBody'),
                            'Multiple request media types do not match a supported generated selector.',
                            'Use equivalent supported representations, a supported SDP/multipart pair, or split the request into separate operations.',
                            true,
                        );
                    }
                }
                $rawSuccessType = $config->generationTarget === GenerationTarget::Server
                    ? $responseRepresentation->serverRawSuccessContentType($operation, $config->typedResponses)
                    : null;
                if ($responseRepresentation->supportsStatusSpecificModelStringSuccess($operation, $spec->components)
                    && (($config->generationTarget === GenerationTarget::Client && !$config->generateFromArray)
                        || ($config->generationTarget === GenerationTarget::Server
                            && (!$config->typedResponses || !$config->generateToArray || $method === 'head')))
                ) {
                    $report(
                        'representation.response',
                        $pointer . '/responses',
                        'Status-specific model and string responses require explicit representation handling.',
                        'Enable model hydration for clients or typed responses and model serialization for non-HEAD servers.',
                        true,
                    );
                }
                foreach ($operation->responses as $status => $response) {
                    $isSupportedServerSuccessAlternatives = $config->generationTarget === GenerationTarget::Server
                        && $config->typedResponses && $config->generateToArray && $method !== 'head'
                        && $responseRepresentation->supportsServerSuccessAlternatives($operation, (string) $status, $spec->components);
                    $isSupportedServerJsonErrorAlternatives = $config->generationTarget === GenerationTarget::Server
                        && $config->typedResponses && $config->generateToArray && $method !== 'head'
                        && preg_match('/^[45][0-9]{2}$/', (string) $status) === 1
                        && $responseRepresentation->supportsServerJsonErrorAlternatives($response, $spec->components);
                    $responsePointer = $this->referencePointer(
                        $operationRaw['responses'][$status] ?? [],
                        Diagnostic::append($pointer . '/responses', (string) $status),
                    );
                    if (preg_match('/^(?:[1-5][0-9]{2}|[1-5]XX|default)$/', (string) $status) !== 1) {
                        $report('response.status', Diagnostic::append($pointer . '/responses', (string) $status), 'Invalid OpenAPI response status.', 'Use an exact HTTP status, a status range, or default.');
                    }
                    if ((string) $status === '2XX') {
                        $report('feature.success-range', Diagnostic::append($pointer . '/responses', (string) $status), 'Success status ranges are not mapped faithfully by the current generator.', 'Declare exact success statuses.');
                    }
                    $responseSchema = null;
                    foreach ($response->content as $type => $media) {
                        $contentPointer = Diagnostic::append($responsePointer . '/content', $type);
                        $normalizedType = $responseRepresentation->normalize($type);
                        if (preg_match('/^[A-Za-z0-9!#$&^_.+*-]+\/[A-Za-z0-9!#$&^_.+*-]+$/', $normalizedType) !== 1
                            || (str_contains($normalizedType, '*')
                                && preg_match('/^(?:\*\/\*|[A-Za-z0-9!#$&^_.+-]+\/\*)$/', $normalizedType) !== 1)
                        ) {
                            $report('representation.response', $contentPointer, 'Response Content-Type is invalid.', 'Use a valid media type.', true);
                            continue;
                        }

                        $kind = $responseRepresentation->kind($type);
                        if ($kind === 'stream') {
                            $report('representation.response', $contentPointer, 'Server-sent events require the separate streaming response API.', 'Use a non-streaming response representation or consume SSE with a dedicated client.', true);
                            continue;
                        }
                        $isSupportedRawSuccess = $method !== 'head' && ctype_digit((string) $status)
                            && (int) $status >= 200 && (int) $status < 300
                            && $rawSuccessType === $type;
                        $isSupportedRawError = $config->generationTarget === GenerationTarget::Server
                            && $config->typedResponses && $method !== 'head'
                            && preg_match('/^[45][0-9]{2}$/', (string) $status) === 1
                            && ($responseRepresentation->singleRawErrorContentType($response) === $type
                                || $responseRepresentation->supportsServerErrorAlternatives($response, $spec->components));
                        if ($config->generationTarget === GenerationTarget::Server && $kind !== 'json' && !$isSupportedRawSuccess && !$isSupportedRawError && !$isSupportedServerSuccessAlternatives) {
                            $report('representation.response', $contentPointer, 'Generated server adapters currently serialize response bodies as JSON.', 'Use a JSON response representation for server generation.', true);
                        }

                        $rawMedia = $this->nodeAt($raw, $contentPointer);
                        $rawSchema = is_array($rawMedia) && is_array($rawMedia['schema'] ?? null)
                            ? $rawMedia['schema']
                            : [];
                        $resolvedSchema = $this->resolveLocalSchema($rawSchema, $raw);
                        $schemaType = $resolvedSchema['type'] ?? null;
                        if ($kind !== 'json' && $schemaType !== null && $schemaType !== 'string') {
                            $report(
                                'representation.response',
                                $contentPointer,
                                'Text and binary response bodies are mapped to PHP strings.',
                                'Declare a string response schema or use a JSON representation for structured data.',
                                true,
                            );
                        }

                        $schemaKey = json_encode($rawSchema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        if ($responseSchema !== null && $responseSchema !== $schemaKey
                            && !$isSupportedServerSuccessAlternatives
                            && !$isSupportedServerJsonErrorAlternatives
                            && !($config->generationTarget === GenerationTarget::Server
                                && $config->typedResponses && $method !== 'head' && $config->generateFromArray
                                && preg_match('/^[45][0-9]{2}$/', (string) $status) === 1
                                && $responseRepresentation->supportsServerErrorAlternatives($response, $spec->components))
                            && !($config->generationTarget === GenerationTarget::Client
                                && $responseRepresentation->supportsClientStringSuccessAlternatives($operation, (string) $status))
                            && !($config->generationTarget === GenerationTarget::Client
                                && $config->generateFromArray
                                && $responseRepresentation->supportsStatusSpecificModelStringSuccess($operation, $spec->components))
                            && !($config->generationTarget === GenerationTarget::Client
                                && $responseRepresentation->hasSingleBodySuccess($operation, (string) $status)
                                && $responseRepresentation->supportsRawSuccessAlternatives($response))
                            && !($config->generationTarget === GenerationTarget::Client
                                && preg_match('/^2[0-9]{2}$/', (string) $status) === 1
                                    && $config->generateFromArray
                                    && $responseRepresentation->hasSingleBodySuccess($operation, (string) $status)
                                    && $responseRepresentation->supportsClientSuccessModelAlternatives(
                                        $response,
                                        $spec->components,
                                    ))
                            && !($config->generationTarget === GenerationTarget::Client
                                && preg_match('/^[45][0-9]{2}$/', (string) $status) === 1
                                && ($responseRepresentation->supportsErrorAlternatives($response)
                                    || (!$config->typedErrorResponses && $responseRepresentation->supportsUntypedJsonErrorAlternatives($response))
                                    || ($config->typedErrorResponses && $config->generateFromArray
                                        && $responseRepresentation->supportsTypedJsonErrorAlternatives($response, $spec->components))))
                        ) {
                            $report(
                                'representation.response',
                                $contentPointer,
                                'Alternative response representations must declare the same schema.',
                                'Use the same response schema for every media type, or split the representations into separate operations.',
                                true,
                            );
                        }

                        $responseSchema ??= $schemaKey;
                    }
                    $this->checkFeatures($this->nodeAt($raw, $responsePointer), $responsePointer, $report, false, $raw['components']['schemas'] ?? [], $config->validationStrategy === ValidationStrategy::NativeMethod);
                }
                if ($operation->requestBody !== null) {
                    $bodyPointer = $this->referencePointer($operationRaw['requestBody'] ?? [], $pointer . '/requestBody');
                    $this->checkFeatures($this->nodeAt($raw, $bodyPointer), $bodyPointer, $report, false, $raw['components']['schemas'] ?? [], $config->validationStrategy === ValidationStrategy::NativeMethod);
                }
                if (is_array($operationRaw)) {
                    $this->checkFeatures($operationRaw, $pointer, $report, false, $raw['components']['schemas'] ?? [], $config->validationStrategy === ValidationStrategy::NativeMethod);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function unwrapMultipartObjectReference(array $schema, array $raw): array
    {
        if (array_diff(array_keys($schema), ['allOf', 'title', 'description']) !== []
            || !is_array($schema['allOf'] ?? null)
            || count($schema['allOf']) !== 1
            || !is_array($schema['allOf'][0] ?? null)
            || array_keys($schema['allOf'][0]) !== ['$ref']
            || !is_string($schema['allOf'][0]['$ref'])
            || !str_starts_with($schema['allOf'][0]['$ref'], '#/components/schemas/')
        ) {
            return $schema;
        }

        $target = $this->nodeAt($raw, substr($schema['allOf'][0]['$ref'], 1));
        if (($target['type'] ?? null) !== 'object' || ($target['nullable'] ?? false) !== false
            || isset($target['$ref']) || isset($target['oneOf']) || isset($target['anyOf'])
            || array_key_exists('enum', $target) || array_key_exists('const', $target)
        ) {
            return $schema;
        }

        return $schema['allOf'][0];
    }

    /** @param array<string, mixed> $schema */
    private function supportsNullableMultipartJsonScalar(array $schema, mixed $encoding): bool
    {
        $types = $schema['type'] ?? null;
        $nullable30 = $this->supportsOpenApi30Nullable
            && is_string($types)
            && in_array($types, ['string', 'integer', 'number', 'boolean'], true)
            && ($schema['nullable'] ?? null) === true;
        if ($nullable30) {
            $types = [$types, 'null'];
        }
        if (!is_array($types) || count($types) !== 2 || !in_array('null', $types, true)
            || count(array_intersect($types, ['string', 'integer', 'number', 'boolean'])) !== 1
            || !is_array($encoding)
            || count($encoding) !== 1
            || !is_string($encoding['contentType'] ?? null)
            || strtolower(trim($encoding['contentType'])) !== 'application/json'
        ) {
            return false;
        }

        $allowed = ['type', 'title', 'description', 'default', 'example', 'examples', 'deprecated'];
        if ($nullable30) {
            $allowed[] = 'nullable';
        }
        if (in_array('integer', $types, true) || in_array('number', $types, true)) {
            $allowed = [...$allowed, 'minimum', 'maximum'];
        } elseif (in_array('string', $types, true)) {
            $allowed = [...$allowed, 'minLength', 'maxLength'];
        }

        return array_diff(array_keys($schema), $allowed) === [];
    }

    /** @param array<string, mixed> $schema */
    private function hasMultipartJsonScalarBounds(array $schema): bool
    {
        return array_key_exists('minimum', $schema) || array_key_exists('maximum', $schema)
            || array_key_exists('minLength', $schema) || array_key_exists('maxLength', $schema);
    }

    /** @param array<string, mixed> $schema */
    private function supportsMultipartJsonObject(array $schema): bool
    {
        if (($schema['additionalProperties'] ?? null) !== false
            || !is_array($schema['properties'] ?? null)
            || isset($schema['allOf']) || isset($schema['anyOf']) || isset($schema['oneOf'])
            || ($schema['nullable'] ?? false) !== false
        ) {
            return false;
        }

        foreach ($schema['properties'] as $property) {
            if (!is_array($property)
                || ($property['nullable'] ?? false) !== false
                || ($property['readOnly'] ?? false) !== false || ($property['writeOnly'] ?? false) !== false
                || (!in_array($property['type'] ?? null, ['string', 'integer', 'number', 'boolean'], true)
                    && !$this->isRedundantMultipartScalarUnion($property))
                || isset($property['$ref']) || isset($property['allOf']) || isset($property['oneOf'])
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>|null
     */
    private function multipartObjectProperties(array $schema, array $raw): ?array
    {
        $objectSchemas = $this->multipartObjectSchemas($schema, $raw);
        if ($objectSchemas === null) {
            return null;
        }
        if (count($objectSchemas) === 1) {
            return $objectSchemas[0]['properties'];
        }

        $properties = [];
        $wireTypes = [];
        foreach ($objectSchemas as $objectSchema) {
            foreach ($objectSchema['properties'] as $name => $property) {
                if (!is_string($name) || !is_array($property)) {
                    return null;
                }
                $wireType = $this->multipartPropertyWireType($property, $raw);
                if ($wireType === null || (isset($wireTypes[$name]) && $wireTypes[$name] !== $wireType)) {
                    return null;
                }
                $wireTypes[$name] = $wireType;
                $properties[$name] ??= $property;
            }
        }

        return $properties;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     *
     * @return list<array<string, mixed>>|null
     */
    private function multipartObjectSchemas(array $schema, array $raw): ?array
    {
        $resolved = $this->resolveLocalSchema($schema, $raw);
        if (!isset($resolved['oneOf'])) {
            if (($resolved['type'] ?? null) === 'object'
                && is_array($resolved['properties'] ?? null)
                && !isset($resolved['allOf']) && !isset($resolved['anyOf'])
            ) {
                return [$resolved];
            }

            return null;
        }

        $reference = $schema['$ref'] ?? null;
        if (!is_string($reference) || !str_starts_with($reference, '#/components/schemas/')
            || array_diff(array_keys($schema), ['$ref']) !== []
            || !is_array($resolved['oneOf']) || count($resolved['oneOf']) < 2
            || !is_array($resolved['discriminator'] ?? null)
            || !is_string($resolved['discriminator']['propertyName'] ?? null)
            || !is_array($resolved['discriminator']['mapping'] ?? null)
        ) {
            return null;
        }

        $discriminator = $resolved['discriminator']['propertyName'];
        $mappings = array_values($resolved['discriminator']['mapping']);
        if (count($mappings) !== count($resolved['oneOf'])) {
            return null;
        }

        $branches = [];
        foreach ($resolved['oneOf'] as $branch) {
            if (!is_array($branch) || !is_string($branch['$ref'] ?? null)
                || !str_starts_with($branch['$ref'], '#/components/schemas/')
                || array_diff(array_keys($branch), ['$ref']) !== []
                || !in_array($branch['$ref'], $mappings, true)
            ) {
                return null;
            }
            $object = $this->resolveLocalSchema($branch, $raw);
            if (($object['type'] ?? null) !== 'object'
                || ($object['additionalProperties'] ?? null) !== false
                || !is_array($object['properties'] ?? null)
                || !is_array($object['required'] ?? null)
                || !is_array($object['properties'][$discriminator] ?? null)
                || ($object['properties'][$discriminator]['type'] ?? null) !== 'string'
                || isset($object['allOf']) || isset($object['oneOf']) || isset($object['anyOf'])
            ) {
                return null;
            }
            if (!in_array($discriminator, $object['required'], true)) {
                $defaultValue = $resolved['x-oai-default-discriminator-value'] ?? null;
                if (!is_string($defaultValue)
                    || ($resolved['discriminator']['mapping'][$defaultValue] ?? null) !== $branch['$ref']
                    || ($object['properties'][$discriminator]['default'] ?? null) !== $defaultValue
                ) {
                    return null;
                }
            }
            $branches[] = $object;
        }

        return $branches;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     */
    private function multipartPropertyWireType(array $schema, array $raw): ?string
    {
        $resolved = $this->resolveLocalSchema($this->unwrapMultipartObjectReference($schema, $raw), $raw);
        if ($this->supportsMultipartBinaryFileChoice($resolved)) {
            return 'binary-choice';
        }
        if ($this->isRedundantMultipartScalarUnion($resolved)) {
            return $this->multipartScalarUnionType($resolved);
        }

        $type = $resolved['type'] ?? null;
        if (in_array($type, ['string', 'integer', 'number', 'boolean'], true)) {
            return $type . (($resolved['format'] ?? null) === 'binary' ? ':binary' : '');
        }
        if ($type === 'array') {
            $item = $this->resolveLocalSchema($resolved['items'] ?? [], $raw);
            if (in_array($item['type'] ?? null, ['string', 'integer', 'number', 'boolean'], true)) {
                return 'array:' . ($item['type'] ?? '') . ':' . ($item['format'] ?? '');
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function isRedundantMultipartScalarUnion(array $schema): bool
    {
        $branches = $schema['anyOf'] ?? null;
        if (!is_array($branches) || count($branches) < 2
            || array_diff(array_keys($schema), ['anyOf', 'title', 'description', 'default', 'example', 'examples', 'deprecated']) !== []
        ) {
            return false;
        }

        $types = [];
        $hasUnconstrainedBranch = false;
        foreach ($branches as $branch) {
            if (!is_array($branch) || !in_array($branch['type'] ?? null, ['string', 'integer', 'number', 'boolean'], true)) {
                return false;
            }
            foreach (array_keys($branch) as $key) {
                if (!in_array($key, [
                    'type', 'enum', 'const', 'title', 'description', 'default', 'example', 'examples', 'deprecated',
                ], true) && !str_starts_with($key, 'x-')) {
                    return false;
                }
            }
            $types[] = $branch['type'];
            if (!array_key_exists('enum', $branch) && !array_key_exists('const', $branch)) {
                $hasUnconstrainedBranch = true;
            }
        }

        return $hasUnconstrainedBranch && count(array_unique($types)) === 1;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function multipartScalarUnionType(array $schema): ?string
    {
        $types = array_values(array_unique(array_map(
            static fn (array $branch): mixed => $branch['type'] ?? null,
            $schema['anyOf'],
        )));

        return count($types) === 1 && is_string($types[0]) ? $types[0] : null;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     */
    private function supportsMultipartObjectUnion(array $schema, array $raw): bool
    {
        return ($branches = $this->multipartObjectSchemas($schema, $raw)) !== null
            && count($branches) > 1
            && $this->multipartObjectProperties($schema, $raw) !== null;
    }

    /** @param array<string, mixed> $schema */
    private function supportsMultipartBinaryFileChoice(array $schema): bool
    {
        if (array_diff(array_keys($schema), ['oneOf', 'description', 'title']) !== []
            || !is_array($schema['oneOf'] ?? null)
            || count($schema['oneOf']) !== 2
        ) {
            return false;
        }

        $hasSingleFile = false;
        $hasFileList = false;
        foreach ($schema['oneOf'] as $branch) {
            if (!is_array($branch) || array_key_exists('$ref', $branch)
                || ($branch['nullable'] ?? false) !== false
            ) {
                return false;
            }
            if (($branch['type'] ?? null) === 'string'
                && ($branch['format'] ?? null) === 'binary'
                && array_diff(array_keys($branch), ['type', 'format', 'description', 'title']) === []
            ) {
                $hasSingleFile = true;
                continue;
            }

            $items = $branch['items'] ?? null;
            if (($branch['type'] ?? null) === 'array'
                && is_array($items)
                && ($items['type'] ?? null) === 'string'
                && ($items['format'] ?? null) === 'binary'
                && array_diff(array_keys($items), ['type', 'format', 'description', 'title']) === []
                && array_diff(array_keys($branch), ['type', 'items', 'maxItems', 'description', 'title']) === []
                && !array_key_exists('minItems', $branch)
                && ($branch['uniqueItems'] ?? false) === false
            ) {
                $hasFileList = true;
                continue;
            }

            return false;
        }

        return $hasSingleFile && $hasFileList;
    }

    /**
     * @param array<string, mixed> $property
     * @param array<string, mixed> $raw
     */
    private function multipartOpenObjectHasSubclass(array $property, array $raw): bool
    {
        $ref = $property['$ref'] ?? null;
        if (!is_string($ref)) {
            return false;
        }
        $target = $this->nodeAt($raw, substr($ref, 1));
        if (!str_starts_with($ref, '#/components/schemas/') || isset($target['$ref'])) {
            return true;
        }
        foreach ($raw['components']['schemas'] ?? [] as $schema) {
            if (!is_array($schema)) {
                continue;
            }
            foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $branch) {
                $branchRef = is_array($branch) ? ($branch['$ref'] ?? null) : null;
                $visited = [];
                while (is_string($branchRef) && str_starts_with($branchRef, '#/components/schemas/')
                    && !isset($visited[$branchRef])
                ) {
                    if ($branchRef === $ref) {
                        return true;
                    }
                    $visited[$branchRef] = true;
                    $branchRef = $this->nodeAt($raw, substr($branchRef, 1))['$ref'] ?? null;
                }
            }
        }

        return false;
    }

    /**
     * @param callable(string, string, string, string, bool=): void $report
     */
    private function checkSchemaNames(string $name, Schema $schema, string $pointer, NamingStrategy $naming, callable $report): void
    {
        $cases = [];
        $enumValues = array_filter($schema->enum ?? [], static fn (mixed $value): bool => $value !== null);
        if ($schema->enum !== null && $enumValues === []) {
            $report('representation.enum', $pointer . '/enum', 'Generated enums require at least one non-null integer, string, or boolean value.', 'Add a string, integer, or boolean enum value.', true);
        }
        $backingType = $enumValues !== [] ? gettype(reset($enumValues)) : null;
        foreach ($schema->enum ?? [] as $index => $value) {
            if ($value === null) {
                continue;
            }
            if (!is_int($value) && !is_string($value) && !is_bool($value)) {
                $report('representation.enum', $pointer . '/enum/' . $index, 'Generated enums require integer, string, or boolean values.', 'Use a homogeneous integer, string, or boolean enum.', true);
                continue;
            }
            if (is_bool($value)
                && ($schema->type !== null || $schema->types !== [])
                && !$schema->hasType('boolean')
            ) {
                $report('representation.enum', $pointer . '/enum/' . $index, 'Boolean enum values require a boolean schema type.', 'Declare the schema type as boolean.', true);
                continue;
            }
            if (gettype($value) !== $backingType) {
                $report('representation.enum', $pointer . '/enum/' . $index, 'Generated enums require one value type.', 'Use a homogeneous integer, string, or boolean enum.', true);
            }
            $case = is_bool($value) ? ($value ? 'TrueValue' : 'FalseValue') : $naming->enumCaseName((string) $value);
            if (isset($cases[$case])) {
                $report('name.enum-collision', $pointer . '/enum/' . $index, 'Enum values normalize to the same case "' . $case . '".', 'Use values with distinct PHP case names.', true);
            }
            $cases[$case] = true;
        }
        foreach ($schema->properties as $wire => $property) {
            $wire = (string) $wire;
            $propertyPointer = Diagnostic::append($pointer . '/properties', $wire);
            if ($property->ref === null && ($property->type === 'object' || $property->properties !== [])) {
                $this->checkSchemaNames($naming->inlineSchemaName($name, $wire), $property, $propertyPointer, $naming, $report);
            } elseif ($property->items !== null && $property->items->ref === null && ($property->items->type === 'object' || $property->items->properties !== [])) {
                $this->checkSchemaNames($naming->inlineSchemaName($name, $wire), $property->items, $propertyPointer . '/items', $naming, $report);
            }
        }
    }

    /**
     * Walk schema-bearing fields only; examples, defaults and extensions are data.
     *
     * @param array<string, mixed> $node
     * @param callable(string, string, string, string, bool=): void $report
     * @param array<string, mixed> $componentSchemas
     */
    private function checkFeatures(
        array $node,
        string $pointer,
        callable $report,
        bool $schema = true,
        array $componentSchemas = [],
        bool $advancedValidationEnabled = false,
    ): void {
        if ($schema) {
            $node = $this->distributeCompositionIntersection($node);
            $intersectionStatus = $this->hasConflictingIntersectionTypes($node, $componentSchemas)
                ? 'unsatisfiable'
                : $this->scalarIntersectionStatus($node, $componentSchemas);
            $objectIntersectionStatus = $intersectionStatus === 'unsupported'
                ? $this->objectIntersectionStatus($node, $componentSchemas)
                : 'unsupported';
            $supportedIntersection = $intersectionStatus === 'supported' || $objectIntersectionStatus === 'supported';
            if ($intersectionStatus === 'unsatisfiable' || $objectIntersectionStatus === 'unsatisfiable') {
                $report(
                    'schema.intersection-unsatisfiable',
                    $pointer,
                    'The schema intersection has no possible values.',
                    'Make the intersected types, bounds, and enum values compatible.',
                    true,
                );
            }

            if ($intersectionStatus !== 'unsatisfiable' && $objectIntersectionStatus === 'unsupported') {
                $hasRefAssertions = false;
                if (isset($node['$ref'])) {
                    foreach (array_keys($node) as $keyword) {
                        if ($keyword === '$ref' || in_array($keyword, Schema::REFERENCE_ANNOTATIONS, true)
                            || str_starts_with((string) $keyword, 'x-')
                            || ($keyword === 'nullable' && !$this->supportsOpenApi30Nullable)
                        ) {
                            continue;
                        }
                        $hasRefAssertions = true;
                        break;
                    }
                }
                $hasObjectComposition = isset($node['allOf']) || $hasRefAssertions;
                if ($hasObjectComposition && $this->containsObjectComposition($node, $componentSchemas)) {
                    $report(
                        'feature.intersection',
                        $pointer,
                        'Object property constraints inside allOf cannot be combined faithfully.',
                        'Use a supported named schema with the combined property constraints.',
                        true,
                    );
                }
            }
            if (isset($node['$ref'])) {
                foreach ($node as $keyword => $value) {
                    if ($keyword === '$ref' || str_starts_with((string) $keyword, 'x-')
                        || in_array($keyword, Schema::REFERENCE_ANNOTATIONS, true)
                        || ($keyword === 'nullable' && !$this->supportsOpenApi30Nullable)
                    ) {
                        continue;
                    }
                    $report(
                        'feature.ref-sibling',
                        Diagnostic::append($pointer, (string) $keyword),
                        'Schema $ref sibling "' . $keyword . '" is preserved but its conjunction with the referenced schema cannot be generated faithfully.',
                        'Use a supported named schema with the combined constraints.',
                        true,
                    );
                }
            }
            foreach ($supportedIntersection ? [] : ($node['allOf'] ?? []) as $index => $member) {
                if (!is_array($member)) {
                    continue;
                }
                $isReferenceSibling = $index === 1 && isset($node['allOf'][0]['$ref']);
                if ($isReferenceSibling && isset($member['type']) && $member['type'] !== 'object') {
                    $report(
                        'feature.ref-sibling',
                        $pointer . '/allOf/' . $index . '/type',
                        'A schema $ref sibling type is preserved as an intersection but cannot be generated faithfully.',
                        'Use a supported named schema with the combined constraints.',
                        true,
                    );
                } elseif (isset($member['type']) && $member['type'] !== 'object') {
                    $report(
                        'feature.intersection',
                        $pointer . '/allOf/' . $index . '/type',
                        'Non-object allOf intersections are not represented faithfully by generated DTOs.',
                        'Use a supported named schema with the combined constraints.',
                        true,
                    );
                }
                $intersectionKeywords = ['enum', 'const', 'format', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'minLength', 'maxLength', 'pattern', 'minItems', 'maxItems', 'uniqueItems', 'oneOf', 'anyOf'];
                if ($this->supportsOpenApi30Nullable) {
                    $intersectionKeywords[] = 'nullable';
                }
                foreach ($intersectionKeywords as $keyword) {
                    if (array_key_exists($keyword, $member)) {
                        $report(
                            $isReferenceSibling ? 'feature.ref-sibling' : 'feature.intersection',
                            $pointer . '/allOf/' . $index . '/' . $keyword,
                            $isReferenceSibling
                                ? 'Schema $ref sibling "' . $keyword . '" is preserved as an intersection but cannot be generated faithfully.'
                                : 'Constraints inside allOf are not combined faithfully by generated DTOs.',
                            'Use a supported named schema with the combined constraints.',
                            true,
                        );
                    }
                }
            }
            $unsupportedKeywords = ['patternProperties', 'unevaluatedProperties', 'prefixItems', 'contains', 'dependentSchemas', 'dependentRequired'];
            if (!$advancedValidationEnabled) {
                array_unshift($unsupportedKeywords, 'not', 'if', 'then', 'else', 'oneOf', 'anyOf');
            }
            foreach ($unsupportedKeywords as $keyword) {
                if (array_key_exists($keyword, $node)) {
                    $report('feature.unsupported', $pointer . '/' . $keyword, 'Schema keyword "' . $keyword . '" is not enforced by generated DTOs.', 'Enforce it outside generated DTOs or simplify the schema.');
                }
            }
            if (is_array($node['type'] ?? null)) {
                $types = array_values(array_unique(array_diff($node['type'], ['null'])));
                if (count($types) > 1 && in_array('object', $types, true) && in_array('array', $types, true)) {
                    $report(
                        'feature.type-union',
                        $pointer . '/type',
                        'The object and array schema types share PHP array representations and cannot be distinguished faithfully.',
                        'Separate object and array values or choose one container type.',
                        true,
                    );
                }
                if (count($types) > 1 && (isset($node['enum']) || array_key_exists('const', $node))) {
                    $report(
                        'feature.type-union',
                        $pointer . '/type',
                        'Enums and const constraints on multiple schema types are not mapped faithfully.',
                        'Use a single schema type or remove the enum/const constraint.',
                        true,
                    );
                }
                if (count($types) > 1 && in_array('object', $types, true)
                    && (($node['properties'] ?? []) !== []
                        || (is_array($node['additionalProperties'] ?? null) && !$this->supportsStringQueryMap($node)))
                ) {
                    $report(
                        'feature.type-union',
                        $pointer . '/type',
                        'Object-specific property constraints in a type union cannot be hydrated and validated faithfully.',
                        'Use a standalone object schema or remove the object-specific constraints.',
                        true,
                    );
                }
                if (count($types) > 1 && in_array($node['format'] ?? null, ['date', 'date-time', 'date-time-only'], true)) {
                    $report(
                        'feature.type-union',
                        $pointer . '/type',
                        'Date-formatted strings in a type union cannot be hydrated without coercing other union members.',
                        'Remove the date format or split the schema into separate contracts.',
                        true,
                    );
                }
            }
        }
        foreach ($node as $field => $value) {
            if (!is_array($value)) {
                continue;
            }
            $childPointer = Diagnostic::append($pointer, (string) $field);
            if (in_array($field, ['schema', 'items', 'additionalProperties', 'not', 'if', 'then', 'else'], true)) {
                $this->checkFeatures($value, $childPointer, $report, true, $componentSchemas, $advancedValidationEnabled);
            } elseif (in_array($field, ['properties', 'allOf', 'oneOf', 'anyOf', 'content', 'responses', 'parameters', 'requestBody'], true)) {
                if ($field === 'requestBody') {
                    $this->checkFeatures($value, $childPointer, $report, false, $componentSchemas, $advancedValidationEnabled);
                    continue;
                }
                foreach ($value as $key => $child) {
                    if (is_array($child)) {
                        $this->checkFeatures($child, Diagnostic::append($childPointer, (string) $key), $report, in_array($field, ['properties', 'allOf', 'oneOf', 'anyOf'], true), $componentSchemas, $advancedValidationEnabled);
                    }
                }
            } elseif (!$schema && $field === 'callbacks') {
                $report('feature.unsupported', $childPointer, 'Callbacks are not generated.', 'Implement callbacks separately.');
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return array<string, mixed>
     */
    private function distributeCompositionIntersection(array $node): array
    {
        if (!isset($node['allOf']) || !is_array($node['allOf'])
            || array_key_exists('oneOf', $node) || array_key_exists('anyOf', $node)
        ) {
            return $node;
        }

        $composition = null;
        $compositionMember = null;
        $intersections = [];
        foreach ($node['allOf'] as $member) {
            if ($this->isCompositionOnlyWrapper($member)) {
                if ($composition !== null) {
                    return $node;
                }
                $composition = array_key_exists('oneOf', $member) ? 'oneOf' : 'anyOf';
                $compositionMember = $member;
            } else {
                $intersections[] = $member;
            }
        }
        if ($composition === null || $compositionMember === null) {
            return $node;
        }
        foreach ($intersections as $member) {
            if (!is_array($member)
                || (($member['type'] ?? null) !== 'object'
                    && (($member['type'] ?? null) !== null || ($member['properties'] ?? []) === []))
            ) {
                return $node;
            }
        }

        $branches = $compositionMember[$composition];
        if ($intersections !== []) {
            $branches = array_map(
                static fn (mixed $branch): array => ['allOf' => [$branch, ...$intersections]],
                $branches,
            );
        }

        unset($node['allOf']);
        $node[$composition] = $branches;

        return $node;
    }

    /**
     * @param mixed $member
     *
     * @phpstan-assert-if-true array<string, mixed> $member
     */
    private function isCompositionOnlyWrapper(mixed $member): bool
    {
        if (!is_array($member)) {
            return false;
        }

        $hasOneOf = isset($member['oneOf']) && is_array($member['oneOf']) && $member['oneOf'] !== [];
        $hasAnyOf = isset($member['anyOf']) && is_array($member['anyOf']) && $member['anyOf'] !== [];
        if ($hasOneOf === $hasAnyOf) {
            return false;
        }
        $composition = $hasOneOf ? 'oneOf' : 'anyOf';
        foreach (array_keys($member) as $keyword) {
            if ($keyword === $composition || in_array($keyword, Schema::REFERENCE_ANNOTATIONS, true)
                || in_array($keyword, ['examples', 'readOnly', 'writeOnly', '$comment'], true)
                || str_starts_with((string) $keyword, 'x-')
            ) {
                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * Undiscriminated component unions use inheritance for referenced branches
     * or wrappers for shared, inline-object, and scalar branches.
     *
     * @param array<string, mixed> $schemas
     * @param callable(string, string, string, string, bool=): void $report
     */
    private function checkUndiscriminatedUnionHydration(array $schemas, GeneratorConfig $config, callable $report): void
    {
        foreach ($schemas as $rootName => $schema) {
            if (!is_array($schema)
                || isset($schema['discriminator'])
                || (($schema['type'] ?? null) !== 'object' && empty($schema['properties']))
            ) {
                continue;
            }
            if ($config->validationStrategy === ValidationStrategy::NativeMethod
                && $config->propertyPresenceMode === PropertyPresenceMode::Sentinel
                && RequiredPropertyUnion::matches($schema)
            ) {
                continue;
            }
            $keyword = !empty($schema['oneOf']) ? 'oneOf' : (!empty($schema['anyOf']) ? 'anyOf' : null);
            if ($keyword === null) {
                continue;
            }
            foreach ($schema[$keyword] as $index => $branch) {
                $pointer = Diagnostic::append(
                    Diagnostic::append(
                        Diagnostic::append('/components/schemas', (string) $rootName),
                        $keyword,
                    ),
                    (string) $index,
                );
                if (is_array($branch)
                    && !array_key_exists('$ref', $branch)
                    && empty($schema['allOf'])
                    && (
                        $this->isSupportedInlineComposedObjectUnionBranch($branch, $schemas)
                        || (
                            empty($branch['allOf'])
                            && (
                                ($branch['type'] ?? null) === 'object'
                                || !empty($branch['properties'])
                                || (
                                    !array_key_exists('type', $branch)
                                    && !array_key_exists('properties', $branch)
                                    && is_array($branch['required'] ?? null)
                                    && $branch['required'] !== []
                                    && empty($branch['oneOf'])
                                    && empty($branch['anyOf'])
                                )
                                || (
                                    empty($schema['properties'])
                                    && empty($schema['required'])
                                    && $this->isSupportedScalarUnionBranch($branch)
                                )
                            )
                        )
                    )
                ) {
                    continue;
                }
                if (!is_array($branch) || !isset($branch['$ref']) || !is_string($branch['$ref'])) {
                    $report(
                        'feature.composition-branch',
                        $pointer,
                        'Undiscriminated top-level unions require inline objects, supported scalar branches, or references to standalone generated object models.',
                        'Extract object branches into components/schemas; composed and non-scalar branches are not supported.',
                        true,
                    );
                    continue;
                }
                $parts = explode('/', $branch['$ref']);
                $branchName = str_replace(['~1', '~0'], ['/', '~'], (string) end($parts));
                $branchSchema = $schemas[$branchName] ?? null;
                if (!is_array($branchSchema)
                    || (($branchSchema['type'] ?? null) !== 'object' && empty($branchSchema['properties']))
                    || !empty($branchSchema['allOf'])
                ) {
                    $report(
                        'feature.composition-branch',
                        $pointer,
                        'Undiscriminated top-level composition branches must be standalone generated object models.',
                        'Use a component object schema without another inheritance parent.',
                        true,
                    );
                    continue;
                }
            }

        }
    }

    /**
     * @param array<string, mixed> $branch
     * @param array<string, mixed> $schemas
     */
    private function isSupportedInlineComposedObjectUnionBranch(array $branch, array $schemas): bool
    {
        if (isset($branch['$ref'])
            || !is_array($branch['allOf'] ?? null)
            || $branch['allOf'] === []
            || !empty($branch['oneOf'])
            || !empty($branch['anyOf'])
        ) {
            return false;
        }

        foreach ($branch['allOf'] as $member) {
            if (!is_array($member)
                || !empty($member['allOf'])
                || !empty($member['oneOf'])
                || !empty($member['anyOf'])
            ) {
                return false;
            }

            if (isset($member['$ref'])) {
                $ref = $member['$ref'];
                if (!is_string($ref) || !str_starts_with($ref, '#/components/schemas/')) {
                    return false;
                }
                $name = str_replace(
                    ['~1', '~0'],
                    ['/', '~'],
                    rawurldecode(substr($ref, strlen('#/components/schemas/'))),
                );
                $referencedSchema = $schemas[$name] ?? null;
                if (!is_array($referencedSchema)
                    || (($referencedSchema['type'] ?? null) !== 'object' && empty($referencedSchema['properties']))
                    || !empty($referencedSchema['allOf'])
                    || !empty($referencedSchema['oneOf'])
                    || !empty($referencedSchema['anyOf'])
                ) {
                    return false;
                }

                continue;
            }

            if (($member['type'] ?? null) !== 'object' && empty($member['properties'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function isSupportedScalarUnionBranch(array $schema): bool
    {
        return in_array($schema['type'] ?? null, ['string', 'integer', 'number', 'boolean'], true)
            && empty($schema['properties'])
            && empty($schema['allOf'])
            && empty($schema['oneOf'])
            && empty($schema['anyOf'])
            && !isset($schema['$ref']);
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $componentSchemas
     */
    private function hasConflictingIntersectionTypes(array $node, array $componentSchemas): bool
    {
        if (!isset($node['allOf']) && !isset($node['$ref'])) {
            return false;
        }

        $typeSets = [];
        $this->collectIntersectionTypes($node, $componentSchemas, [], $typeSets);
        $intersection = null;
        foreach ($typeSets as $types) {
            $intersection = $intersection === null ? $types : array_intersect($intersection, $types);
            if ($intersection === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $componentSchemas
     * @param array<string, true> $visited
     * @param list<list<string>> $typeSets
     */
    private function collectIntersectionTypes(array $node, array $componentSchemas, array $visited, array &$typeSets): void
    {
        $types = $node['type'] ?? null;
        $types = is_string($types) ? [$types] : $types;
        if (is_array($types) && $types !== []) {
            $stringTypes = array_values(array_filter($types, 'is_string'));
            if (count($stringTypes) === count($types)
                && array_diff($stringTypes, ['null', 'boolean', 'object', 'array', 'number', 'integer', 'string']) === []
            ) {
                if (in_array('number', $stringTypes, true)) {
                    $stringTypes[] = 'integer';
                }
                if (($node['nullable'] ?? false) === true) {
                    $stringTypes[] = 'null';
                }
                $typeSets[] = array_values(array_unique($stringTypes));
            }
        }

        $ref = $node['$ref'] ?? null;
        if (is_string($ref) && str_starts_with($ref, '#/components/schemas/')) {
            $name = str_replace(['~1', '~0'], ['/', '~'], rawurldecode(substr($ref, strlen('#/components/schemas/'))));
            if (!isset($visited[$name]) && isset($componentSchemas[$name]) && is_array($componentSchemas[$name])) {
                $this->collectIntersectionTypes($componentSchemas[$name], $componentSchemas, $visited + [$name => true], $typeSets);
            }
        }
        if (is_array($node['allOf'] ?? null)) {
            foreach ($node['allOf'] as $member) {
                if (is_array($member)) {
                    $this->collectIntersectionTypes($member, $componentSchemas, $visited, $typeSets);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $componentSchemas
     *
     * @return 'supported'|'unsupported'|'unsatisfiable'
     */
    private function scalarIntersectionStatus(array $node, array $componentSchemas): string
    {
        if (!isset($node['allOf']) && !isset($node['$ref'])) {
            return 'unsupported';
        }
        $compositionStatus = $this->scalarCompositionIntersectionStatus($node, $componentSchemas);
        if ($compositionStatus !== null) {
            return $compositionStatus;
        }
        $leaves = [];
        if (!$this->collectScalarIntersectionLeaves($node, $componentSchemas, [], $leaves)) {
            return 'unsupported';
        }

        $typeSet = null;
        $enum = null;
        $minLength = null;
        $maxLength = null;
        $minimum = null;
        $maximum = null;
        $exclusiveMinimum = false;
        $exclusiveMaximum = false;
        $multipleOf = null;
        $formats = [];
        $hasType = false;
        $minItems = null;
        $maxItems = null;
        $itemSchemas = [];
        $allowsNull = null;
        foreach ($leaves as $leaf) {
            $allowed = [
                '$ref', 'allOf', ...Schema::REFERENCE_ANNOTATIONS, 'x-*',
                'type', 'nullable', 'format', 'enum', 'const', 'minLength', 'maxLength', 'pattern',
                'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf',
                'minItems', 'maxItems', 'uniqueItems', 'items',
            ];
            foreach (array_keys($leaf) as $keyword) {
                if (in_array($keyword, $allowed, true) || str_starts_with((string) $keyword, 'x-')) {
                    continue;
                }

                return 'unsupported';
            }
            if (isset($leaf['type'])) {
                $types = is_array($leaf['type']) ? $leaf['type'] : [$leaf['type']];
                if ($types === [] || array_diff($types, ['string', 'integer', 'number', 'boolean', 'array', 'null']) !== []) {
                    return 'unsupported';
                }
                $hasType = true;
                $leafAllowsNull = in_array('null', $types, true) || ($leaf['nullable'] ?? false) === true;
                $allowsNull = $allowsNull === null ? $leafAllowsNull : $allowsNull && $leafAllowsNull;
                if ($typeSet === null) {
                    $typeSet = $types;
                } else {
                    $previousTypes = $typeSet;
                    $typeSet = array_values(array_intersect($previousTypes, $types));
                    if ((in_array('integer', $previousTypes, true) && in_array('number', $types, true))
                        || (in_array('number', $previousTypes, true) && in_array('integer', $types, true))
                    ) {
                        $typeSet[] = 'integer';
                    }
                    $typeSet = array_values(array_unique($typeSet));
                    if ($typeSet === []) {
                        return 'unsatisfiable';
                    }
                }
            }
            $values = $leaf['enum'] ?? (array_key_exists('const', $leaf) ? [$leaf['const']] : null);
            if ($values !== null) {
                if (!is_array($values)) {
                    return 'unsupported';
                }
                $enum = $enum === null
                    ? array_values($values)
                    : array_values(array_filter($enum, static fn (mixed $value): bool => in_array($value, $values, true)));
                if ($enum === []) {
                    return 'unsatisfiable';
                }
            }
            if (isset($leaf['minLength'])) {
                $minLength = max($minLength ?? $leaf['minLength'], $leaf['minLength']);
            }
            if (isset($leaf['maxLength'])) {
                $maxLength = min($maxLength ?? $leaf['maxLength'], $leaf['maxLength']);
            }
            if (isset($leaf['minimum']) || (isset($leaf['exclusiveMinimum']) && !is_bool($leaf['exclusiveMinimum']))) {
                $value = $leaf['minimum'] ?? $leaf['exclusiveMinimum'];
                $exclusive = is_bool($leaf['exclusiveMinimum'] ?? null) ? $leaf['exclusiveMinimum'] : isset($leaf['exclusiveMinimum']);
                if ($minimum === null || $value > $minimum || (($value <=> $minimum) === 0 && $exclusive)) {
                    $minimum = $value;
                    $exclusiveMinimum = $exclusive;
                }
            }
            if (isset($leaf['maximum']) || (isset($leaf['exclusiveMaximum']) && !is_bool($leaf['exclusiveMaximum']))) {
                $value = $leaf['maximum'] ?? $leaf['exclusiveMaximum'];
                $exclusive = is_bool($leaf['exclusiveMaximum'] ?? null) ? $leaf['exclusiveMaximum'] : isset($leaf['exclusiveMaximum']);
                if ($maximum === null || $value < $maximum || (($value <=> $maximum) === 0 && $exclusive)) {
                    $maximum = $value;
                    $exclusiveMaximum = $exclusive;
                }
            }
            if (isset($leaf['multipleOf'])) {
                if ($multipleOf === null) {
                    $multipleOf = $leaf['multipleOf'];
                } elseif (($multipleOf <=> $leaf['multipleOf']) !== 0) {
                    if (!is_int($multipleOf) || !is_int($leaf['multipleOf'])
                        || $multipleOf < 1 || $leaf['multipleOf'] < 1
                    ) {
                        return 'unsupported';
                    }
                    $gcd = $this->greatestCommonDivisor($multipleOf, $leaf['multipleOf']);
                    $factor = intdiv($multipleOf, $gcd);
                    if ($factor > intdiv(PHP_INT_MAX, $leaf['multipleOf'])) {
                        return 'unsupported';
                    }
                    $multipleOf = $factor * $leaf['multipleOf'];
                }
            }
            if (isset($leaf['format']) && !in_array($leaf['format'], $formats, true)) {
                $formats[] = $leaf['format'];
            }
            if (isset($leaf['minItems'])) {
                $minItems = max($minItems ?? $leaf['minItems'], $leaf['minItems']);
            }
            if (isset($leaf['maxItems'])) {
                $maxItems = min($maxItems ?? $leaf['maxItems'], $leaf['maxItems']);
            }
            if (isset($leaf['items']) && is_array($leaf['items']) && $leaf['items'] !== []) {
                $itemSchemas[] = $leaf['items'];
            }
        }
        $nonNullTypes = array_values(array_filter($typeSet ?? [], static fn (mixed $type): bool => $type !== 'null'));
        if (!$hasType || count($formats) > 1 || count($nonNullTypes) > 1
            || ($nonNullTypes !== [] && $nonNullTypes[0] === 'array' && ($minLength !== null || $maxLength !== null || $minimum !== null || $maximum !== null || $enum !== null || $formats !== []))
            || ($nonNullTypes !== [] && $nonNullTypes[0] !== 'array' && ($minItems !== null || $maxItems !== null || $itemSchemas !== []))
        ) {
            return 'unsupported';
        }
        if ($minLength !== null && $maxLength !== null && $minLength > $maxLength) {
            return 'unsatisfiable';
        }
        if ($minimum !== null && $maximum !== null
            && ($minimum > $maximum || (($minimum <=> $maximum) === 0 && ($exclusiveMinimum || $exclusiveMaximum)))
        ) {
            return 'unsatisfiable';
        }
        if ($minItems !== null && $maxItems !== null && $minItems > $maxItems) {
            return 'unsatisfiable';
        }
        if ($enum !== null) {
            $enum = array_values(array_filter(
                $enum,
                fn (mixed $value): bool => $this->enumValueSatisfiesConstraints(
                    $value,
                    $typeSet ?? [],
                    $allowsNull ?? false,
                    $minLength,
                    $maxLength,
                    $minimum,
                    $maximum,
                    $exclusiveMinimum,
                    $exclusiveMaximum,
                ),
            ));
            if ($enum === []) {
                return 'unsatisfiable';
            }
        }
        if (count($itemSchemas) > 1) {
            $itemStatus = $this->scalarIntersectionStatus(['allOf' => $itemSchemas], $componentSchemas);
            if ($itemStatus === 'unsupported') {
                $itemStatus = $this->objectIntersectionStatus(['allOf' => $itemSchemas], $componentSchemas);
            }
            if ($itemStatus === 'unsatisfiable') {
                if (($minItems ?? 0) > 0) {
                    return $itemStatus;
                }
                if (!$this->hasDisjointScalarIntersectionTypes($itemSchemas, $componentSchemas)) {
                    return 'unsupported';
                }
            }
            if ($itemStatus === 'unsupported') {
                return $itemStatus;
            }
        }

        return 'supported';
    }

    /**
     * @param list<array<string, mixed>> $schemas
     * @param array<string, mixed> $componentSchemas
     */
    private function hasDisjointScalarIntersectionTypes(array $schemas, array $componentSchemas): bool
    {
        $typeSets = [];
        foreach ($schemas as $schema) {
            $leaves = [];
            if (!$this->collectScalarIntersectionLeaves($schema, $componentSchemas, [], $leaves)) {
                return false;
            }
            foreach ($leaves as $leaf) {
                $types = $leaf['type'] ?? null;
                $types = is_array($types) ? $types : (is_string($types) ? [$types] : []);
                if ($types !== [] && array_diff($types, ['string', 'integer', 'number', 'boolean', 'array', 'null']) === []) {
                    $typeSets[] = $types;
                }
            }
        }

        $intersection = null;
        foreach ($typeSets as $types) {
            if (in_array('number', $types, true)) {
                $types[] = 'integer';
            }
            $intersection = $intersection === null ? $types : array_intersect($intersection, $types);
            if ($intersection === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $componentSchemas
     *
     * @return 'supported'|'unsupported'|'unsatisfiable'|null
     */
    private function scalarCompositionIntersectionStatus(array $node, array $componentSchemas): ?string
    {
        if (!is_array($node['allOf'] ?? null)) {
            return null;
        }

        $compositionIndex = null;
        $composition = null;
        foreach ($node['allOf'] as $index => $member) {
            if (!is_array($member) || !isset($member['oneOf']) || !is_array($member['oneOf'])
                || $member['oneOf'] === [] || isset($member['anyOf'])
            ) {
                continue;
            }
            if ($composition !== null) {
                return null;
            }
            $compositionIndex = $index;
            $composition = $member;
        }
        if ($compositionIndex === null || $composition === null) {
            return null;
        }

        $branches = $composition['oneOf'];
        $otherAssertions = array_values($node['allOf']);
        unset($otherAssertions[$compositionIndex]);
        unset($composition['oneOf'], $composition['anyOf']);
        if (isset($composition['$ref'])) {
            return null;
        }
        if ($composition !== []) {
            $otherAssertions[] = $composition;
        }
        if ($otherAssertions === []) {
            return null;
        }
        foreach ($otherAssertions as $assertion) {
            if (is_array($assertion) && isset($assertion['$ref'])) {
                return null;
            }
        }

        $supportedBranches = 0;
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                return 'unsupported';
            }
            $status = $this->scalarIntersectionStatus(['allOf' => [$branch, ...$otherAssertions]], $componentSchemas);
            if ($status === 'unsupported') {
                return 'unsupported';
            }
            if ($status === 'supported') {
                ++$supportedBranches;
            }
        }

        return match ($supportedBranches) {
            0 => 'unsatisfiable',
            1 => 'supported',
            default => 'unsupported',
        };
    }

    private function greatestCommonDivisor(int $left, int $right): int
    {
        while ($right !== 0) {
            [$left, $right] = [$right, $left % $right];
        }

        return $left;
    }

    /**
     * @param list<mixed> $types
     */
    private function enumValueSatisfiesConstraints(
        mixed $value,
        array $types,
        bool $allowsNull,
        ?int $minLength,
        ?int $maxLength,
        int|float|null $minimum,
        int|float|null $maximum,
        bool $exclusiveMinimum,
        bool $exclusiveMaximum,
    ): bool {
        if ($value === null) {
            return $types === [] || in_array('null', $types, true) || $allowsNull;
        }

        $nonNullTypes = array_values(array_filter($types, static fn (mixed $type): bool => $type !== 'null'));
        if ($nonNullTypes !== []) {
            $matchesType = false;
            foreach ($nonNullTypes as $type) {
                $matchesType = $matchesType || match ($type) {
                    'string' => is_string($value),
                    'integer' => is_int($value),
                    'number' => is_int($value) || is_float($value),
                    'boolean' => is_bool($value),
                    default => false,
                };
            }
            if (!$matchesType) {
                return false;
            }
        }

        if (is_string($value)) {
            $length = mb_strlen($value);
            if (($minLength !== null && $length < $minLength) || ($maxLength !== null && $length > $maxLength)) {
                return false;
            }
        }

        if ((is_int($value) || is_float($value))
            && (($minimum !== null && ($value < $minimum || ($exclusiveMinimum && ($value <=> $minimum) === 0)))
                || ($maximum !== null && ($value > $maximum || ($exclusiveMaximum && ($value <=> $maximum) === 0))))
        ) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $componentSchemas
     * @param array<string, true> $visited
     *
     * @return 'supported'|'unsupported'|'unsatisfiable'
     */
    private function objectIntersectionStatus(array $node, array $componentSchemas, array $visited = []): string
    {
        if (!isset($node['allOf']) && !isset($node['$ref'])) {
            return 'unsupported';
        }
        $branches = [];
        $resolvedRefs = [];
        if (!$this->collectObjectIntersectionBranches($node, $componentSchemas, $visited, $branches, $resolvedRefs)) {
            return 'unsupported';
        }
        $visited += array_fill_keys($resolvedRefs, true);
        $hasObjectBranch = false;
        foreach ($branches as $branch) {
            $types = is_array($branch['type'] ?? null)
                ? $branch['type']
                : (isset($branch['type']) ? [$branch['type']] : []);
            $hasObjectBranch = $hasObjectBranch || in_array('object', $types, true);
        }

        $propertySchemas = [];
        $requiredProperties = [];
        $minProperties = null;
        $maxProperties = null;
        $closedObjectProperties = [];
        foreach ($branches as $branch) {
            foreach ($branch['properties'] ?? [] as $name => $property) {
                if (!is_array($property)) {
                    return 'unsupported';
                }
                $propertySchemas[$name][] = $property;
            }
            $requiredProperties = array_merge($requiredProperties, $branch['required'] ?? []);
            if (isset($branch['minProperties'])) {
                $minProperties = max($minProperties ?? $branch['minProperties'], $branch['minProperties']);
            }
            if (isset($branch['maxProperties'])) {
                $maxProperties = min($maxProperties ?? $branch['maxProperties'], $branch['maxProperties']);
            }
            if (array_key_exists('additionalProperties', $branch) && $branch['additionalProperties'] === false) {
                $closedObjectProperties[] = array_map('strval', array_keys($branch['properties'] ?? []));
            }
        }
        if (!$hasObjectBranch) {
            return 'unsupported';
        }
        if (($minProperties !== null && $maxProperties !== null && $minProperties > $maxProperties)
            || ($maxProperties !== null && count(array_unique($requiredProperties)) > $maxProperties)
        ) {
            return 'unsatisfiable';
        }
        foreach ($closedObjectProperties as $allowedProperties) {
            if (array_diff(array_keys($propertySchemas), $allowedProperties) !== []) {
                return 'unsupported';
            }
        }
        foreach ($propertySchemas as $schemas) {
            if (count($schemas) < 2) {
                continue;
            }
            $firstSchema = $schemas[0];
            $allIdentical = true;
            foreach (array_slice($schemas, 1) as $propertySchema) {
                if ($propertySchema !== $firstSchema) {
                    $allIdentical = false;
                    break;
                }
            }
            if ($allIdentical) {
                continue;
            }

            if (\MaxBeckers\OpenApiGenerator\Loader\NullableReferenceIntersection::supportsRaw($schemas, $componentSchemas)) {
                continue;
            }
            $propertyIntersection = ['allOf' => $schemas];
            $status = $this->scalarIntersectionStatus($propertyIntersection, $componentSchemas);
            if ($status === 'unsupported') {
                $status = $this->objectIntersectionStatus($propertyIntersection, $componentSchemas, $visited);
            }
            if ($status !== 'supported') {
                return $status;
            }
        }

        return 'supported';
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $componentSchemas
     * @param array<string, true> $visited
     * @param list<array<string, mixed>> $branches
     * @param list<string> $resolvedRefs
     */
    private function collectObjectIntersectionBranches(
        array $node,
        array $componentSchemas,
        array $visited,
        array &$branches,
        array &$resolvedRefs,
    ): bool {
        if (isset($node['$ref']) && is_string($node['$ref'])) {
            $ref = $node['$ref'];
            if (!str_starts_with($ref, '#/components/schemas/')) {
                return false;
            }
            $name = str_replace(['~1', '~0'], ['/', '~'], rawurldecode(substr($ref, strlen('#/components/schemas/'))));
            if ($name === '' || isset($visited[$name]) || !isset($componentSchemas[$name]) || !is_array($componentSchemas[$name])) {
                return false;
            }
            $resolvedRefs[] = $name;
            $visited[$name] = true;
            if (!$this->collectObjectIntersectionBranches($componentSchemas[$name], $componentSchemas, $visited, $branches, $resolvedRefs)) {
                return false;
            }
            unset($node['$ref']);
        }

        $types = is_array($node['type'] ?? null)
            ? $node['type']
            : (isset($node['type']) ? [$node['type']] : []);
        if (($types !== [] && !in_array('object', $types, true))
            || array_diff($types, ['object', 'null']) !== []
        ) {
            return false;
        }
        if (isset($node['properties']) && !is_array($node['properties'])) {
            return false;
        }
        if (isset($node['required']) && !is_array($node['required'])) {
            return false;
        }
        foreach (array_keys($node) as $keyword) {
            if (in_array($keyword, [
                'allOf', ...Schema::REFERENCE_ANNOTATIONS, 'x-*', 'type', 'properties', 'required',
                'additionalProperties', 'discriminator', 'nullable', 'minProperties', 'maxProperties', 'not',
            ], true) || str_starts_with((string) $keyword, 'x-')) {
                continue;
            }

            return false;
        }
        if (($node['additionalProperties'] ?? true) !== true && ($node['additionalProperties'] ?? null) !== false) {
            return false;
        }
        if (isset($node['allOf'])) {
            if (!is_array($node['allOf'])) {
                return false;
            }
            $base = $node;
            unset($base['allOf']);
            if (array_diff(array_keys($base), [...Schema::REFERENCE_ANNOTATIONS, 'x-*']) !== []) {
                $branches[] = $base;
            }
            foreach ($node['allOf'] as $member) {
                if (!is_array($member)
                    || !$this->collectObjectIntersectionBranches($member, $componentSchemas, $visited, $branches, $resolvedRefs)
                ) {
                    return false;
                }
            }

            return true;
        }
        if (($node['type'] ?? null) === 'object' || ($node['properties'] ?? []) !== [] || ($node['required'] ?? []) !== []) {
            $branches[] = $node;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $componentSchemas
     * @param array<string, true> $visited
     */
    private function containsObjectComposition(array $node, array $componentSchemas, array $visited = []): bool
    {
        if (($node['type'] ?? null) === 'object' || isset($node['properties'])) {
            return true;
        }
        $ref = $node['$ref'] ?? null;
        if (is_string($ref) && str_starts_with($ref, '#/components/schemas/')) {
            $name = str_replace(['~1', '~0'], ['/', '~'], rawurldecode(substr($ref, strlen('#/components/schemas/'))));
            if (!isset($visited[$name]) && isset($componentSchemas[$name]) && is_array($componentSchemas[$name])
                && $this->containsObjectComposition($componentSchemas[$name], $componentSchemas, $visited + [$name => true])
            ) {
                return true;
            }
        }
        foreach ($node['allOf'] ?? [] as $member) {
            if (is_array($member) && $this->containsObjectComposition($member, $componentSchemas, $visited)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $componentSchemas
     * @param array<string, true> $visited
     * @param list<array<string, mixed>> $leaves
     */
    private function collectScalarIntersectionLeaves(array $node, array $componentSchemas, array $visited, array &$leaves): bool
    {
        if (isset($node['anyOf'])) {
            $nullableUnion = $this->nullableScalarUnion($node);
            if ($nullableUnion === null) {
                return false;
            }
            $node = $nullableUnion;
        }

        if (isset($node['$ref']) && is_string($node['$ref'])) {
            $ref = $node['$ref'];
            if (!str_starts_with($ref, '#/components/schemas/')) {
                return false;
            }
            $name = str_replace(['~1', '~0'], ['/', '~'], rawurldecode(substr($ref, strlen('#/components/schemas/'))));
            if ($name === '' || isset($visited[$name]) || !isset($componentSchemas[$name]) || !is_array($componentSchemas[$name])) {
                return false;
            }
            $visited[$name] = true;
            if (!$this->collectScalarIntersectionLeaves($componentSchemas[$name], $componentSchemas, $visited, $leaves)) {
                return false;
            }
            unset($node['$ref']);
        }
        if (isset($node['allOf'])) {
            if (!is_array($node['allOf'])) {
                return false;
            }
            $base = $node;
            unset($base['allOf']);
            if (array_diff(array_keys($base), [...Schema::REFERENCE_ANNOTATIONS, 'x-*']) !== []) {
                $leaves[] = $base;
            }
            foreach ($node['allOf'] as $member) {
                if (!is_array($member) || !$this->collectScalarIntersectionLeaves($member, $componentSchemas, $visited, $leaves)) {
                    return false;
                }
            }

            return true;
        }
        if ($node !== []) {
            $leaves[] = $node;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return array<string, mixed>|null
     */
    private function nullableScalarUnion(array $node): ?array
    {
        if ($this->supportsOpenApi30Nullable || !is_array($node['anyOf']) || count($node['anyOf']) !== 2
            || array_diff(array_keys($node), ['anyOf', ...Schema::REFERENCE_ANNOTATIONS, 'x-*']) !== []
        ) {
            return null;
        }

        $scalarBranch = null;
        $hasNullBranch = false;
        foreach ($node['anyOf'] as $branch) {
            if (!is_array($branch)) {
                return null;
            }
            if (($branch['type'] ?? null) === 'null'
                && array_diff(array_keys($branch), ['type', ...Schema::REFERENCE_ANNOTATIONS, 'x-*']) === []
            ) {
                $hasNullBranch = true;
                continue;
            }
            if ($scalarBranch !== null
                || !in_array($branch['type'] ?? null, ['string', 'integer', 'number', 'boolean'], true)
                || isset($branch['$ref']) || isset($branch['allOf']) || isset($branch['oneOf']) || isset($branch['anyOf'])
                || isset($branch['properties']) || isset($branch['items'])
            ) {
                return null;
            }
            $supportedKeywords = [
                'type', 'enum', 'format', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum',
                'multipleOf', 'minLength', 'maxLength', 'pattern', 'description', 'title', 'default', 'example',
                'examples', 'deprecated', 'readOnly', 'writeOnly', '$comment', 'nullable',
            ];
            foreach (array_keys($branch) as $keyword) {
                if (in_array($keyword, $supportedKeywords, true) || str_starts_with((string) $keyword, 'x-')) {
                    continue;
                }

                return null;
            }
            $scalarBranch = $branch;
        }
        if (!$hasNullBranch || $scalarBranch === null) {
            return null;
        }

        $type = $scalarBranch['type'];
        $scalarBranch['type'] = [$type, 'null'];
        if (isset($scalarBranch['enum']) && !in_array(null, $scalarBranch['enum'], true)) {
            $scalarBranch['enum'][] = null;
        }

        return $scalarBranch;
    }

    private function isValidJsonResponseMediaType(mixed $type): bool
    {
        return is_string($type)
            && preg_match('/^[a-z0-9!#$%&\'`.+^_|~-]+\/[a-z0-9!#$%&\'`.+^_|~-]+$/i', $type) === 1
            && strtolower($type) !== 'text/event-stream';
    }

    private function validNamespace(string $namespace): bool
    {
        return preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*(?:\\\\[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)*$/', $namespace) === 1;
    }

    /** @param array<string, mixed> $node */
    private function referencePointer(array $node, string $pointer): string
    {
        $ref = $node['$ref'] ?? null;

        return is_string($ref) && str_starts_with($ref, '#/') ? rawurldecode(substr($ref, 1)) : $pointer;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     */
    private function supportsFormUrlEncodedSchema(array $schema, array $raw): bool
    {
        $schema = $this->resolveLocalSchema($schema, $raw);
        if (
            (($schema['type'] ?? null) !== 'object' && !isset($schema['properties']))
            || !is_array($schema['properties'] ?? [])
            || is_array($schema['additionalProperties'] ?? null)
            || isset($schema['allOf'])
            || isset($schema['oneOf'])
            || isset($schema['anyOf'])
        ) {
            return false;
        }

        foreach ($schema['properties'] ?? [] as $property) {
            if (!is_array($property)) {
                return false;
            }
            $property = $this->resolveLocalSchema($property, $raw);
            if (isset($property['allOf']) || isset($property['oneOf']) || isset($property['anyOf'])) {
                return false;
            }
            if (($property['type'] ?? null) === 'array') {
                $item = $property['items'] ?? null;
                if (!is_array($item) || !$this->isFormScalarSchema($this->resolveLocalSchema($item, $raw), false)) {
                    return false;
                }
            } elseif (!$this->isFormScalarSchema($property, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function isFormScalarSchema(array $schema, bool $nullable): bool
    {
        if (isset($schema['allOf']) || isset($schema['oneOf']) || isset($schema['anyOf'])
            || ($schema['format'] ?? null) === 'binary'
        ) {
            return false;
        }

        $type = $schema['type'] ?? null;
        if (is_array($type)) {
            $types = array_values(array_unique(array_diff($type, ['null'])));
            if (($nullable && count($types) > 1) || (!$nullable && (count($types) !== 1 || in_array('null', $type, true)))) {
                return false;
            }
            $type = $types[0] ?? null;
        }
        if (!in_array($type, ['string', 'integer', 'number', 'boolean'], true)
            && !($type === null && is_array($schema['enum'] ?? null))
        ) {
            return false;
        }

        foreach ($schema['enum'] ?? [] as $value) {
            if (!is_string($value) && !is_int($value) && !is_float($value) && !is_bool($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>
     */
    private function resolveLocalSchema(array $schema, array $raw): array
    {
        $visited = [];
        for ($depth = 0; $depth < 16; $depth++) {
            $ref = $schema['$ref'] ?? null;
            if (!is_string($ref) || !str_starts_with($ref, '#/') || isset($visited[$ref])) {
                break;
            }
            $visited[$ref] = true;
            $target = $this->nodeAt($raw, substr($ref, 1));
            if ($target === []) {
                break;
            }
            unset($schema['$ref']);
            $schema = array_replace($target, $schema);
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>
     */
    private function nodeAt(array $raw, string $pointer): array
    {
        $node = $raw;
        foreach (explode('/', substr($pointer, 1)) as $token) {
            $key = str_replace(['~1', '~0'], ['/', '~'], $token);
            if (!is_array($node) || !array_key_exists($key, $node)) {
                return [];
            }
            $node = $node[$key];
        }

        return is_array($node) ? $node : [];
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $componentSchemas
     *
     * @return array<string, mixed>
     */
    private function resolveParameterSchema(array $schema, array $componentSchemas, int $depth = 0): array
    {
        if ($depth >= 16 || !isset($schema['$ref']) || !is_string($schema['$ref'])) {
            return $schema;
        }

        if (preg_match('~^#/components/schemas/([^/]+)$~', $schema['$ref'], $matches) !== 1) {
            return $schema;
        }

        $name = rawurldecode(str_replace(['~1', '~0'], ['/', '~'], $matches[1]));
        $target = $componentSchemas[$name] ?? null;
        if (!is_array($target)) {
            return $schema;
        }

        return $this->resolveParameterSchema($target, $componentSchemas, $depth + 1);
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $componentSchemas
     * @param callable(string, string, string, string, bool=): void $report
     */
    private function validateParameterSerialization(
        \MaxBeckers\OpenApiGenerator\Spec\Parameter $parameter,
        array $schema,
        array $componentSchemas,
        string $pointer,
        callable $report,
    ): void {
        $style = $parameter->style ?? (in_array($parameter->in, ['query', 'cookie'], true) ? 'form' : 'simple');
        $explode = $parameter->explode ?? ($style === 'form');
        $types = $schema['type'] ?? null;
        $types = is_array($types) ? $types : (is_string($types) ? [$types] : []);
        $isArray = in_array('array', $types, true);
        $isObject = in_array('object', $types, true)
            || isset($schema['properties'])
            || array_key_exists('additionalProperties', $schema);
        $scalarArray = !$isArray || $this->isScalarParameterSchema(
            is_array($schema['items'] ?? null) ? $schema['items'] : [],
            $componentSchemas,
        );
        $supported = match ($parameter->in) {
            'query' => $isObject
                ? (($style === 'deepObject' && $explode
                        && ($this->hasFlatObjectProperties($schema, $componentSchemas)
                            || (!$parameter->required && !$parameter->allowReserved
                                && $parameter->schema?->ref === null && $this->supportsStringQueryMap($schema))))
                    || ($style === 'form' && $explode && $this->hasFlatObjectProperties($schema, $componentSchemas)))
                : ($isArray
                    ? $scalarArray && ($style === 'form' || (in_array($style, ['spaceDelimited', 'pipeDelimited'], true) && !$explode))
                    : $style === 'form'),
            'path' => $style === 'simple' && !$isObject && !$isArray && !$parameter->allowReserved,
            'header' => $style === 'simple' && !$isObject && $scalarArray && !$parameter->allowReserved,
            'cookie' => $style === 'form' && !$isObject && $scalarArray && (!$isArray || !$explode) && !$parameter->allowReserved,
            default => false,
        };

        if ($parameter->allowReserved && $parameter->in !== 'query') {
            $report(
                'parameter.serialization',
                $pointer . '/allowReserved',
                'allowReserved is supported only for query parameters.',
                'Remove allowReserved or move the parameter to the query.',
                true,
            );
        }
        if (!$supported) {
            $report(
                'parameter.serialization',
                $pointer,
                sprintf(
                    'Unsupported parameter serialization for %s parameter "%s" (style=%s, explode=%s, schema=%s).',
                    $parameter->in,
                    $parameter->name,
                    $style,
                    $explode ? 'true' : 'false',
                    $isObject ? 'object' : ($isArray ? 'array' : 'scalar'),
                ),
                'Use query form scalars, arrays, or flat objects; non-exploded spaceDelimited/pipeDelimited arrays; flat-object deepObject; simple scalar path/header parameters; or form scalar and non-exploded array cookies.',
                true,
            );
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $componentSchemas
     */
    private function hasFlatObjectProperties(array $schema, array $componentSchemas): bool
    {
        if (($schema['properties'] ?? []) === []
            || (array_key_exists('additionalProperties', $schema) && $schema['additionalProperties'] !== false)
        ) {
            return false;
        }

        foreach ($schema['properties'] ?? [] as $property) {
            if (!is_array($property)) {
                return false;
            }
            if (!$this->isScalarParameterSchema($property, $componentSchemas)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $schema */
    private function supportsStringQueryMap(array $schema): bool
    {
        $value = $schema['additionalProperties'] ?? null;
        $keys = $schema['propertyNames'] ?? ['type' => 'string', 'minLength' => 0];
        $types = $schema['type'] ?? null;
        $objectTypes = $types === 'object' || (is_array($types)
            && in_array('null', $types, true)
            && array_values(array_unique(array_diff($types, ['null']))) === ['object']);
        if (!$objectTypes
            || ($schema['properties'] ?? []) !== []
            || !is_array($value) || ($value['type'] ?? null) !== 'string'
            || !is_array($keys) || ($keys['type'] ?? null) !== 'string'
            || array_diff(array_keys($schema), ['type', 'additionalProperties', 'propertyNames', 'minProperties', 'maxProperties', 'description', 'title', 'example', 'examples', 'deprecated']) !== []
            || array_diff(array_keys($value), ['type', 'minLength', 'maxLength', 'description', 'title']) !== []
            || array_diff(array_keys($keys), ['type', 'minLength', 'maxLength', 'description', 'title']) !== []
        ) {
            return false;
        }

        foreach ([[$schema, 'minProperties', 'maxProperties'], [$keys, 'minLength', 'maxLength'], [$value, 'minLength', 'maxLength']] as [$bounds, $min, $max]) {
            foreach ([$min, $max] as $bound) {
                if (array_key_exists($bound, $bounds) && (!is_int($bounds[$bound]) || $bounds[$bound] < 0)) {
                    return false;
                }
            }
            if (isset($bounds[$min], $bounds[$max]) && $bounds[$min] > $bounds[$max]) {
                return false;
            }
        }

        if (($schema['minProperties'] ?? 0) !== 0) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $componentSchemas
     */
    private function isScalarParameterSchema(array $schema, array $componentSchemas, int $depth = 0): bool
    {
        if ($depth >= 16) {
            return false;
        }
        $schema = $this->resolveParameterSchema($schema, $componentSchemas, $depth);
        if (isset($schema['$ref']) || isset($schema['properties']) || array_key_exists('additionalProperties', $schema)) {
            return false;
        }
        $types = $schema['type'] ?? null;
        $types = is_array($types) ? $types : (is_string($types) ? [$types] : []);

        return $types === [] || count(array_diff($types, ['string', 'integer', 'number', 'boolean', 'null'])) === 0;
    }
}
