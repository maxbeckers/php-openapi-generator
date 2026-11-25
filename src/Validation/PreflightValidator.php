<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Generator\NamingStrategy;
use MaxBeckers\OpenApiGenerator\Generator\ResponseRepresentation;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Spec\Schema;

final class PreflightValidator
{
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
        $this->checkUndiscriminatedUnionHydration($raw['components']['schemas'] ?? [], $report);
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
                    'resolverequestmediatype',
                    'validatenativerequestpayload', 'validatenativeresponsepayload',
                    'validatesymfonyrequestpayload', 'validatesymfonyresponsepayload',
                ], true)) {
                    $report('name.reserved-method', $pointer . '/operationId', 'PHP method "' . $name . '" is reserved by the generated client.', 'Choose a different operationId.', true);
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
                        $schemaType = $resolvedSchema['type'] ?? null;
                        if ($schemaType !== 'object' && !isset($rawSchema['$ref']) && !isset($resolvedSchema['properties'])) {
                            $unsupportedRepresentation = true;
                        }
                        if (isset($resolvedSchema['allOf']) || isset($resolvedSchema['oneOf']) || isset($resolvedSchema['anyOf'])) {
                            $unsupportedRepresentation = true;
                        }
                        foreach ($resolvedSchema['properties'] ?? [] as $field => $property) {
                            if (!is_array($property)) {
                                continue;
                            }
                            $resolvedProperty = $this->resolveLocalSchema($property, $raw);
                            $propertyType = $resolvedProperty['type'] ?? null;
                            if ($propertyType === 'array') {
                                $propertyType = $this->resolveLocalSchema($resolvedProperty['items'] ?? [], $raw)['type'] ?? null;
                            }
                            if (!in_array($propertyType, ['string', 'integer', 'number', 'boolean'], true)) {
                                $unsupportedRepresentation = true;
                            }
                            if (($resolvedProperty['type'] ?? null) === 'array'
                                && ($this->resolveLocalSchema($resolvedProperty['items'] ?? [], $raw)['format'] ?? null) === 'binary'
                            ) {
                                $unsupportedRepresentation = true;
                            }
                        }
                        $encoding = is_array($rawMedia) && is_array($rawMedia['encoding'] ?? null) ? $rawMedia['encoding'] : [];
                        foreach ($encoding as $field => $fieldEncoding) {
                            if (!array_key_exists($field, $resolvedSchema['properties'] ?? [])) {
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
                            if (isset($fieldEncoding['style']) && $fieldEncoding['style'] !== 'form') {
                                $unsupportedRepresentation = true;
                            }
                            if (($fieldEncoding['explode'] ?? true) === false
                                && ($resolvedSchema['properties'][$field]['type'] ?? null) === 'array'
                            ) {
                                $unsupportedRepresentation = true;
                            }
                        }
                    }
                    $requestRepresentations[] = [
                        'pointer' => $contentPointer,
                        'encoding' => $encodingKind,
                        'schema' => $rawSchema,
                        'mediaEncoding' => $rawMedia['encoding'] ?? [],
                        'unsupported' => $unsupportedRepresentation,
                    ];
                    if ($unsupportedRepresentation) {
                        $report(
                            'representation.request',
                            $contentPointer,
                            'Request content type "' . $type . '" has no generated body encoder for its schema or encoding metadata.',
                            'Use a string raw body, a multipart object, JSON, or a form-urlencoded object of scalar fields and scalar arrays.',
                            true,
                        );
                    }
                }
                if (count($requestRepresentations) > 1) {
                    $firstRepresentation = $requestRepresentations[0];
                    $compatibleRepresentations = true;
                    foreach ($requestRepresentations as $representation) {
                        if ($representation['unsupported']
                            || $representation['encoding'] !== $firstRepresentation['encoding']
                            || $representation['schema'] !== $firstRepresentation['schema']
                            || $representation['mediaEncoding'] !== $firstRepresentation['mediaEncoding']
                        ) {
                            $compatibleRepresentations = false;
                            break;
                        }
                    }
                    if (!$compatibleRepresentations) {
                        $report(
                            'representation.request',
                            $this->referencePointer($operationRaw['requestBody'] ?? [], $pointer . '/requestBody'),
                            'Multiple request media types require identical schemas and body encodings for the generated selector.',
                            'Use equivalent supported representations or split the request into separate operations.',
                            true,
                        );
                    }
                }
                foreach ($operation->responses as $status => $response) {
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
                        $normalizedType = ResponseRepresentation::normalize($type);
                        if (preg_match('/^[A-Za-z0-9!#$&^_.+*-]+\/[A-Za-z0-9!#$&^_.+*-]+$/', $normalizedType) !== 1) {
                            $report('representation.response', $contentPointer, 'Response Content-Type is invalid.', 'Use a valid media type.', true);
                            continue;
                        }

                        $kind = ResponseRepresentation::kind($type);
                        if ($kind === 'stream') {
                            $report('representation.response', $contentPointer, 'Server-sent events require the separate streaming response API.', 'Use a non-streaming response representation or consume SSE with a dedicated client.', true);
                            continue;
                        }
                        if ($config->generationTarget === GenerationTarget::Server && $kind !== 'json') {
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
                        if ($responseSchema !== null && $responseSchema !== $schemaKey) {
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
            $intersectionStatus = $this->scalarIntersectionStatus($node, $componentSchemas);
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

            if ($objectIntersectionStatus === 'unsupported') {
                $hasRefAssertions = false;
                if (isset($node['$ref'])) {
                    foreach (array_keys($node) as $keyword) {
                        if ($keyword === '$ref' || in_array($keyword, Schema::REFERENCE_ANNOTATIONS, true)
                            || str_starts_with((string) $keyword, 'x-')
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
                foreach (['enum', 'const', 'format', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'minLength', 'maxLength', 'pattern', 'minItems', 'maxItems', 'uniqueItems', 'nullable', 'oneOf', 'anyOf'] as $keyword) {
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
                        || is_array($node['additionalProperties'] ?? null))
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
     * Undiscriminated component unions hydrate to a generated base class, so their
     * branches must be unique generated object subclasses.
     *
     * @param array<string, mixed> $schemas
     * @param callable(string, string, string, string, bool=): void $report
     */
    private function checkUndiscriminatedUnionHydration(array $schemas, callable $report): void
    {
        $owners = [];
        foreach ($schemas as $rootName => $schema) {
            if (!is_array($schema)
                || isset($schema['discriminator'])
                || (($schema['type'] ?? null) !== 'object' && empty($schema['properties']))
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
                if (!is_array($branch) || !isset($branch['$ref']) || !is_string($branch['$ref'])) {
                    $report(
                        'feature.composition-branch',
                        $pointer,
                        'Undiscriminated top-level composition hydration requires branches that reference generated object models.',
                        'Extract each object branch into components/schemas and reference it.',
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
                $owners[$branchName][$rootName] = $pointer;
            }
        }

        foreach ($owners as $branchName => $roots) {
            if (count($roots) < 2) {
                continue;
            }
            foreach ($roots as $pointer) {
                $report(
                    'feature.composition-branch',
                    $pointer,
                    'A generated object branch cannot extend multiple undiscriminated composition base models: ' . $branchName . '.',
                    'Use distinct branch models for each top-level composition.',
                    true,
                );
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
        $allowsNull = false;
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
                $allowsNull = $allowsNull || in_array('null', $types, true) || ($leaf['nullable'] ?? false) === true;
                if ($typeSet === null) {
                    $typeSet = $types;
                } else {
                    $previousTypes = $typeSet;
                    $typeSet = array_values(array_intersect($previousTypes, $types));
                    if ($typeSet === [] && in_array('integer', $previousTypes, true) && in_array('number', $types, true)) {
                        $typeSet = ['integer'];
                    } elseif ($typeSet === [] && in_array('number', $previousTypes, true) && in_array('integer', $types, true)) {
                        $typeSet = ['integer'];
                    } elseif ($typeSet === []) {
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
                    $allowsNull,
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
        if ($itemSchemas !== []) {
            $itemStatus = $this->scalarIntersectionStatus(['allOf' => $itemSchemas], $componentSchemas);
            if ($itemStatus === 'unsupported') {
                $itemStatus = $this->objectIntersectionStatus(['allOf' => $itemSchemas], $componentSchemas);
            }
            if ($itemStatus !== 'supported') {
                return $itemStatus;
            }
        }

        return 'supported';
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
        $hasNullableBranch = false;
        $hasNonNullableObjectBranch = false;
        foreach ($branches as $branch) {
            $hasNullableBranch = $hasNullableBranch || ($branch['nullable'] ?? false) === true;
            $hasNonNullableObjectBranch = $hasNonNullableObjectBranch
                || (($branch['type'] ?? null) === 'object' && ($branch['nullable'] ?? false) !== true);
        }
        if ($hasNullableBranch && !$hasNonNullableObjectBranch) {
            return 'unsupported';
        }

        $propertySchemas = [];
        foreach ($branches as $branch) {
            foreach ($branch['properties'] ?? [] as $name => $property) {
                if (!is_array($property)) {
                    return 'unsupported';
                }
                $propertySchemas[$name][] = $property;
            }
        }
        foreach ($propertySchemas as $schemas) {
            if (count($schemas) < 2) {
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

        if (isset($node['type']) && $node['type'] !== 'object') {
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
                'additionalProperties', 'discriminator', 'nullable',
            ], true) || str_starts_with((string) $keyword, 'x-')) {
                continue;
            }

            return false;
        }
        if (($node['additionalProperties'] ?? true) !== true) {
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
                ? $style === 'deepObject' && $explode && $this->hasFlatObjectProperties($schema, $componentSchemas)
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
                'Use query form scalars and arrays, non-exploded spaceDelimited/pipeDelimited arrays, or flat-object deepObject; use simple scalar parameters in path/header and form scalars or non-exploded arrays in cookies.',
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
