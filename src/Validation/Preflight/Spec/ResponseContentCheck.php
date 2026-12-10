<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Response;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\RawNode;

/**
 * Checks each media type of one response: validity, streaming, raw bodies and alternative schemas.
 */
final class ResponseContentCheck
{
    private const MEDIA_TYPE_PATTERN = '/^[A-Za-z0-9!#$&^_.+*-]+\/[A-Za-z0-9!#$&^_.+*-]+$/';
    private const WILDCARD_PATTERN = '/^(?:\*\/\*|[A-Za-z0-9!#$&^_.+-]+\/\*)$/';
    private const SUCCESS_MIN = 200;
    private const SUCCESS_MAX = 300;

    public function check(ResponseScope $scope, ?string $rawSuccessType, SpecValidationContext $context): void
    {
        $firstSchemaKey = null;
        foreach ($scope->response->content as $type => $media) {
            $pointer = Diagnostic::append($scope->pointer . '/content', $type);
            if (!$this->isValidMediaType($context->responseRules->normalize($type))) {
                $context->reporter->report('representation.response', $pointer, 'Response Content-Type is invalid.', 'Use a valid media type.', true);
                continue;
            }
            $rawSchema = $this->rawSchema($pointer, $context);
            $resolvedSchema = RawNode::resolveLocalSchema($rawSchema, $context->raw);
            $kind = $context->responseRules->kind($type);
            if ($context->target->isClient() && str_contains($type, '*') && isset($resolvedSchema[OpenApi::TYPE])
                && $resolvedSchema[OpenApi::TYPE] !== OpenApi::TYPE_STRING
            ) {
                $kind = 'json';
            }
            if ($kind === 'stream') {
                $this->checkStream($scope, $pointer, $context);
                continue;
            }
            if ($kind !== 'json' && $context->target->isServer() && !$this->isSupportedServerRawBody($scope, $type, $rawSuccessType, $context)) {
                $context->reporter->report('representation.response', $pointer, 'Generated server adapters currently serialize response bodies as JSON.', 'Use a JSON response representation for server generation.', true);
            }
            $this->checkTextSchema($kind, $rawSchema, $pointer, $context);
            $schemaKey = json_encode($rawSchema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($firstSchemaKey !== null && $firstSchemaKey !== $schemaKey && !$this->allowsSchemaAlternatives($scope, $context)) {
                $context->reporter->report(
                    'representation.response',
                    $pointer,
                    'Alternative response representations must declare the same schema.',
                    'Use the same response schema for every media type, or split the representations into separate operations.',
                    true,
                );
            }
            $firstSchemaKey ??= $schemaKey;
        }
    }

    private function isValidMediaType(string $type): bool
    {
        return preg_match(self::MEDIA_TYPE_PATTERN, $type) === 1
            && (!str_contains($type, '*') || preg_match(self::WILDCARD_PATTERN, $type) === 1);
    }

    private function checkStream(ResponseScope $scope, string $pointer, SpecValidationContext $context): void
    {
        if ($this->supportsTypedStream($scope, $context)) {
            return;
        }
        $suggestion = $context->target->isClient()
            ? 'Use a typed client or a non-streaming response representation.'
            : 'Use a typed Symfony, Laravel, or PSR-15 server or a non-streaming response representation.';
        $context->reporter->report('representation.response', $pointer, 'Server-sent events require the separate streaming response API.', $suggestion, true);
    }

    private function supportsTypedStream(ResponseScope $scope, SpecValidationContext $context): bool
    {
        $config = $context->config;
        if (!$config->typedResponses || !$scope->isSuccess()) {
            return false;
        }
        if ($context->target->isClient()) {
            return true;
        }
        if (!$context->target->isTypedFrameworkServer()) {
            return false;
        }
        $operation = $scope->operation->operation;
        $components = $context->spec->components;

        return count($scope->response->content) === 1
            || ($config->generateToArray && $context->responseRules->supportsServerSentEventJsonAlternative($operation, $scope->status, $components))
            || ($config->generateToArray && $context->responseRules->supportsServerSuccessAlternatives($operation, $scope->status, $components, true));
    }

    private function isSupportedServerRawBody(ResponseScope $scope, string $type, ?string $rawSuccessType, SpecValidationContext $context): bool
    {
        if ($scope->serverSuccessAlternatives) {
            return true;
        }
        $isSuccess = !$scope->isHead() && ctype_digit($scope->status)
            && (int) $scope->status >= self::SUCCESS_MIN && (int) $scope->status < self::SUCCESS_MAX
            && $rawSuccessType === $type;
        $rules = $context->responseRules;
        $isError = $context->config->typedResponses && !$scope->isHead() && $scope->isError()
            && ($rules->singleRawErrorContentType($scope->response) === $type
                || $rules->supportsServerErrorAlternatives($scope->response, $context->spec->components));

        return $isSuccess || $isError;
    }

    /** @return array<string, mixed> */
    private function rawSchema(string $contentPointer, SpecValidationContext $context): array
    {
        $rawMedia = $context->nodeAt($contentPointer);

        return is_array($rawMedia[OpenApi::SCHEMA] ?? null) ? $rawMedia[OpenApi::SCHEMA] : [];
    }

    /** @param array<string, mixed> $rawSchema */
    private function checkTextSchema(string $kind, array $rawSchema, string $pointer, SpecValidationContext $context): void
    {
        $schemaType = RawNode::resolveLocalSchema($rawSchema, $context->raw)[OpenApi::TYPE] ?? null;
        if ($kind !== 'json' && $schemaType !== null && $schemaType !== 'string'
            && !$this->isStructuredMediaSchema($rawSchema, $schemaType)
        ) {
            $context->reporter->report(
                'representation.response',
                $pointer,
                'Text and binary response bodies are mapped to PHP strings.',
                'Declare a string response schema or use a JSON representation for structured data.',
                true,
            );
        }
    }

    /** @param array<string, mixed> $rawSchema */
    private function isStructuredMediaSchema(array $rawSchema, mixed $schemaType): bool
    {
        if ($schemaType === OpenApi::TYPE_OBJECT
            && (($rawSchema[OpenApi::PROPERTIES] ?? []) !== []
                || (is_string($rawSchema[OpenApi::REF] ?? null)
                    && SchemaReference::isComponentSchema($rawSchema[OpenApi::REF])))
        ) {
            return true;
        }

        return $schemaType === OpenApi::TYPE_ARRAY && is_array($rawSchema[OpenApi::ITEMS] ?? null);
    }

    private function allowsSchemaAlternatives(ResponseScope $scope, SpecValidationContext $context): bool
    {
        if ($scope->serverSuccessAlternatives || $scope->serverJsonErrorAlternatives) {
            return true;
        }
        if ($context->target->isClient()) {
            return $this->clientAllowsSchemaAlternatives($scope, $context);
        }
        $config = $context->config;

        return $context->target->isServer()
            && $config->typedResponses && !$scope->isHead() && $config->generateFromArray
            && $scope->isError()
            && $context->responseRules->supportsServerErrorAlternatives($scope->response, $context->spec->components);
    }

    private function clientAllowsSchemaAlternatives(ResponseScope $scope, SpecValidationContext $context): bool
    {
        $config = $context->config;
        $rules = $context->responseRules;
        $operation = $scope->operation->operation;
        $response = $scope->response;
        $components = $context->spec->components;
        if ($rules->supportsClientStringSuccessAlternatives($operation, $scope->status)
            || ($config->generateFromArray && $rules->supportsStatusSpecificModelStringSuccess($operation, $components))
        ) {
            return true;
        }
        if ($scope->isError() && $this->supportsClientStructuredErrorAlternatives($response, $context)) {
            return true;
        }
        $singleBodySuccess = $rules->hasSingleBodySuccess($operation, $scope->status);
        if ($singleBodySuccess && $rules->supportsRawSuccessAlternatives($response)) {
            return true;
        }

        if ($scope->isSuccess() && $config->generateFromArray && $singleBodySuccess
            && $rules->supportsClientSuccessModelAlternatives($response, $components)
        ) {
            return true;
        }

        return $scope->isError()
            && ($rules->supportsErrorAlternatives($response)
                || (!$config->typedErrorResponses && $rules->supportsUntypedJsonErrorAlternatives($response))
                || ($config->typedErrorResponses && $config->generateFromArray
                    && $rules->supportsTypedJsonErrorAlternatives($response, $components)));
    }

    private function supportsClientStructuredErrorAlternatives(Response $response, SpecValidationContext $context): bool
    {
        if (count($response->content) !== 2) {
            return false;
        }
        $hasJson = false;
        $hasStructuredRaw = false;
        foreach ($response->content as $type => $media) {
            if (str_contains($type, '*')) {
                return false;
            }
            $kind = $context->responseRules->kind($type);
            if ($kind === 'json') {
                if ($media->schema !== null) {
                    return false;
                }
                $hasJson = true;
                continue;
            }
            if (!in_array($kind, ['text', 'binary'], true) || $media->schema?->ref === null
                || !SchemaReference::isComponentSchema($media->schema->ref)
            ) {
                return false;
            }
            $schema = $context->spec->components->schemas[SchemaReference::componentName($media->schema->ref)] ?? null;
            if ($schema === null || ($schema->type !== OpenApi::TYPE_OBJECT && $schema->properties === [])) {
                return false;
            }
            $hasStructuredRaw = true;
        }

        return $hasJson && $hasStructuredRaw;
    }
}
