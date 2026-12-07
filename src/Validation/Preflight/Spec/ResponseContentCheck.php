<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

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
            $kind = $context->responseRules->kind($type);
            if ($kind === 'stream') {
                $this->checkStream($scope, $pointer, $context);
                continue;
            }
            if ($kind !== 'json' && $context->target->isServer() && !$this->isSupportedServerRawBody($scope, $type, $rawSuccessType, $context)) {
                $context->reporter->report('representation.response', $pointer, 'Generated server adapters currently serialize response bodies as JSON.', 'Use a JSON response representation for server generation.', true);
            }
            $rawSchema = $this->rawSchema($pointer, $context);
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

        return is_array($rawMedia['schema'] ?? null) ? $rawMedia['schema'] : [];
    }

    /** @param array<string, mixed> $rawSchema */
    private function checkTextSchema(string $kind, array $rawSchema, string $pointer, SpecValidationContext $context): void
    {
        $schemaType = RawNode::resolveLocalSchema($rawSchema, $context->raw)['type'] ?? null;
        if ($kind !== 'json' && $schemaType !== null && $schemaType !== 'string') {
            $context->reporter->report(
                'representation.response',
                $pointer,
                'Text and binary response bodies are mapped to PHP strings.',
                'Declare a string response schema or use a JSON representation for structured data.',
                true,
            );
        }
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
}
