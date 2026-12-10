<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Operation;
use MaxBeckers\OpenApiGenerator\Spec\Response;
use MaxBeckers\OpenApiGenerator\Spec\Schema;

readonly class ResponseResolver
{
    public function __construct(
        private GeneratorConfig $config,
        private ResponseRepresentationRules $responseRepresentation,
        private PhpTypeMapper $typeMapper,
    ) {
    }
    /**
     * @return array{string, bool, list<string>, list<string>, array<string, string|null>, array<string, array<string, string>>, list<string>, bool, array<string, string|null>}
     */
    public function resolveReturnType(Operation $operation, Components $components): array
    {
        $successCodes = [];
        $errorCodes = [];
        $successResponses = [];
        $successMediaResponses = [];
        $errorResponses = [];
        $nullableSuccessPayload = false;

        foreach ($operation->responses as $statusCode => $response) {
            $code = (string) $statusCode;
            $isSuccess = $code !== OpenApi::DEFAULT
                && (int) $code >= 200 && (int) $code < 300;

            if ($isSuccess) {
                $successCodes[] = $code;
                $successResponses[$code] = $this->resolveResponseType($response, $components);
                $successMediaResponses[$code] = $this->resolveResponseMediaTypes($response, $components);
                foreach ($response->content as $mediaType) {
                    $nullableSuccessPayload = $nullableSuccessPayload
                        || ($mediaType->schema !== null && $this->typeMapper->isNullableSchema($mediaType->schema, $components));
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
        if ($successResponses === [] && isset($operation->responses[OpenApi::DEFAULT])) {
            unset($errorResponses[OpenApi::DEFAULT]);
            $response = $operation->responses[OpenApi::DEFAULT];
            $successResponses[OpenApi::DEFAULT] = $this->resolveResponseType($response, $components);
            $successMediaResponses[OpenApi::DEFAULT] = $this->resolveResponseMediaTypes($response, $components);
            foreach ($response->content as $mediaType) {
                $nullableSuccessPayload = $nullableSuccessPayload
                    || ($mediaType->schema !== null && $this->typeMapper->isNullableSchema($mediaType->schema, $components));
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
    public function resolveResponseMediaTypes(Response $response, Components $components): array
    {
        $representations = [];
        foreach ($response->content as $contentType => $mediaType) {
            $schema = $mediaType->schema;
            if ($this->responseRepresentation->kind((string) $contentType) === 'stream') {
                $type = 'stream';
            } elseif ($this->responseRepresentation->kind((string) $contentType) !== 'json') {
                $type = 'string';
            } elseif ($schema !== null) {
                $type = $this->responseRepresentation->isOpenJsonObject($schema)
                    ? 'object'
                    : $this->typeMapper->schemaToPhpType($schema, $components);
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
            if ($this->responseRepresentation->kind($contentType) === 'stream') {
                return 'stream';
            }
            if ($this->responseRepresentation->kind($contentType) !== 'json') {
                return 'string';
            }
            if ($schema !== null) {
                $type = $this->typeMapper->schemaToPhpType($schema, $components);

                return $type === 'mixed'
                    && !$this->isUnmodeledJsonObjectSchema($schema, $contentType, $components)
                    ? null
                    : $type;
            }
        }

        return null;
    }

    public function hasUnmodeledJsonObjectSuccess(Operation $operation, Components $components): bool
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

        if (!$hasExplicitSuccess && isset($operation->responses[OpenApi::DEFAULT])) {
            foreach ($operation->responses[OpenApi::DEFAULT]->content as $contentType => $mediaType) {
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
            && $schema->type === OpenApi::TYPE_OBJECT
            && $this->typeMapper->schemaToPhpType($schema, $components) === 'mixed';
    }

    private function resolveJsonResponseType(Response $response, Components $components): ?string
    {
        foreach ($response->content as $contentType => $mediaType) {
            if ($mediaType->schema !== null && $this->responseRepresentation->kind($contentType) === 'json') {
                $type = $this->typeMapper->schemaToPhpType($mediaType->schema, $components);

                return $type === 'mixed' ? null : $type;
            }
        }

        return null;
    }

}
