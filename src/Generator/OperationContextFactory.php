<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Generator\Context\FormField;
use MaxBeckers\OpenApiGenerator\Generator\Context\MultipartField;
use MaxBeckers\OpenApiGenerator\Generator\Context\OperationContext;
use MaxBeckers\OpenApiGenerator\Generator\Context\OperationIdentity;
use MaxBeckers\OpenApiGenerator\Generator\Context\OperationParameters;
use MaxBeckers\OpenApiGenerator\Generator\Context\ParameterContext;
use MaxBeckers\OpenApiGenerator\Generator\Context\RequestBodyContext;
use MaxBeckers\OpenApiGenerator\Generator\Context\ResponseContext;
use MaxBeckers\OpenApiGenerator\Generator\Context\SecurityRequirements;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Operation;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

readonly class OperationContextFactory
{
    private ResponseRepresentationRules $responseRepresentation;
    private PhpTypeMapper $typeMapper;
    private ParameterResolver $parameterResolver;
    private RequestBodyResolver $requestBodyResolver;
    private ResponseResolver $responseResolver;

    public function __construct(
        private GeneratorConfig $config,
        private NamingStrategy $naming,
        SchemaResolver $resolver,
    ) {
        $this->responseRepresentation = new ResponseRepresentationRules($config->jsonResponseMediaTypes);
        $this->typeMapper = new PhpTypeMapper($naming, $resolver, $config);
        $this->parameterResolver = new ParameterResolver($naming, $this->typeMapper);
        $this->requestBodyResolver = new RequestBodyResolver($config, $resolver, $this->responseRepresentation, $this->typeMapper);
        $this->responseResolver = new ResponseResolver($config, $this->responseRepresentation, $this->typeMapper);
    }
    /**
     * @param list<list<string>>|null $security
     */
    public function build(
        string $path,
        string $httpMethod,
        Operation $operation,
        Components $components,
        ?array $security = null,
    ): OperationContext {
        $operationId = $operation->operationId !== null
            ? lcfirst($this->naming->className($operation->operationId))
            : $httpMethod . $this->naming->className(str_replace(['/', '{', '}'], '_', $path));

        [$pathParams, $queryParams, $headerParams, $cookieParams] = $this->parameterResolver->resolve(
            $operation->parameters,
            $components,
        );

        $pathParamsByWireName = [];
        foreach ($pathParams as $pathParam) {
            $pathParamsByWireName[$pathParam->identity->wireName] = $pathParam;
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
                $valueExpression .= $pathParam->type->isBooleanEnum
                    ? "->toArray() ? 'true' : 'false'"
                    : '->value';
                if ($pathParam->type->isBooleanEnum) {
                    $valueExpression = '(' . $valueExpression . ')';
                    $needsCast = false;
                }
            } elseif ($pathParam !== null && $pathParam->type->valueType === 'bool' && !$pathParam->isArray()) {
                $valueExpression = '(' . $valueExpression . " ? 'true' : 'false')";
                $needsCast = false;
            } elseif ($pathParam !== null && $pathParam->type->format !== null) {
                $needsCast = false;
            }
            $encoder = $pathParam !== null && $pathParam->serialization->multiSegment ? '$this->encodeMultiSegmentPath' : 'rawurlencode';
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
        ] = $this->requestBodyResolver->resolve(
            $operation,
            $components,
        );
        $requestSchema = $requestBodyContentType !== null
            ? ($operation->requestBody?->content[$requestBodyContentType]->schema ?? null)
            : null;
        $requestBodyAllowsNull = !$requestBodyRequired && $requestSchema !== null && $this->typeMapper->isNullableSchema($requestSchema, $components);
        $requestShapeSchema = $requestSchema !== null && $requestSchema->ref !== null
            ? ($components->schemas[SchemaReference::lastSegment($requestSchema->ref)] ?? null)
            : $requestSchema;
        $requestShapeTypes = $requestShapeSchema->types ?? [];
        $requestBodyRequiresJsonObject = $requestShapeSchema !== null
            && $requestShapeSchema->hasType(OpenApi::TYPE_OBJECT)
            && array_diff($requestShapeTypes, [OpenApi::TYPE_OBJECT, 'null']) === [];
        $requestMediaTypeParameterName = 'requestMediaType';
        $parameterNames = array_map(
            static fn (ParameterContext $parameter): string => $parameter->identity->name,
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

        [$returnType, $returnsArray, $successCodes, $errorCodes, $successResponses, $successMediaResponses, $returnTypes, $returnsNullable, $errorResponses] = $this->responseResolver->resolveReturnType(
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
                        $this->typeMapper->schemaToPhpType($media->schema, $components);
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
                    $representations = $this->responseResolver->resolveResponseMediaTypes($response, $components);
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
                    $serverMediaAlternatives[(int) $status] = $this->responseResolver->resolveResponseMediaTypes($response, $components);
                }
            }
        }

        return new OperationContext(
            identity: new OperationIdentity(
                operationId: $operationId,
                httpMethod: $httpMethod,
                path: $path,
                phpPath: $phpPath,
                tags: $operation->tags,
                summary: $operation->summary,
                description: $operation->description,
                deprecated: $operation->deprecated,
            ),
            parameters: new OperationParameters(
                path: $pathParams,
                query: $queryParams,
                header: $headerParams,
                cookie: $cookieParams,
            ),
            request: new RequestBodyContext(
                type: $requestBodyType,
                required: $requestBodyRequired,
                contentType: $requestBodyContentType,
                contentTypes: $requestBodyContentTypes,
                mediaTypeParameterName: $requestMediaTypeParameterName,
                multipartFilesParameterName: $multipartFilesParameterName,
                encoding: $requestBodyEncoding,
                multipartFields: array_map(MultipartField::fromArray(...), $requestBodyMultipartFields),
                formFields: array_map(FormField::fromArray(...), $requestBodyFormFields),
                jsonFields: $requestBodyJsonFields,
                isEnum: $requestBodyType !== null && $this->typeMapper->isEnumType(
                    str_ends_with($requestBodyType, '[]') ? substr($requestBodyType, 0, -2) : $requestBodyType,
                    $components,
                ),
                multipartAllowsAdditionalProperties: $requestBodyMultipartAllowsAdditionalProperties,
                jsonAllowsAdditionalProperties: $requestBodyJsonAllowsAdditionalProperties,
                allowsNull: $requestBodyAllowsNull,
                requiresJsonObject: $requestBodyRequiresJsonObject,
                multipartTypeCheckRequired: $requestBodyMultipartTypeCheckRequired,
                jsonTypeCheckRequired: $requestBodyJsonTypeCheckRequired,
            ),
            response: new ResponseContext(
                returnType: $returnType,
                returnsArray: $returnsArray,
                successCodes: $successCodes,
                errorCodes: $errorCodes,
                successResponses: $successResponses,
                returnTypes: $returnTypes,
                returnsNullable: $returnsNullable,
                errorResponses: $errorResponses,
                errorMediaModels: $errorMediaModels,
                successMediaResponses: $successMediaResponses,
                serverMediaAlternatives: $serverMediaAlternatives,
                serverSingleJsonSuccessModels: $serverSingleJsonSuccessModels,
                clientStatusMediaResponses: $clientStatusMediaResponses,
                clientArrayObjectUnionMedia: $clientArrayObjectUnionMedia,
                returnsEnum: $this->typeMapper->isEnumType(str_replace('[]', '', $returnType), $components),
                unmodeledJsonObjectResponse: $this->responseResolver->hasUnmodeledJsonObjectSuccess($operation, $components),
                operation: $operation,
                httpMethod: $httpMethod,
                representation: $this->responseRepresentation,
            ),
            security: new SecurityRequirements($security),
        );
    }

}
