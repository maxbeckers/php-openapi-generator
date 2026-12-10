<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Response;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\RawNode;

/**
 * Checks response statuses and that every response representation has a generated encoder/decoder.
 */
final class ResponseCheck implements OperationCheck
{
    private const STATUS_PATTERN = '/^(?:[1-5][0-9]{2}|[1-5]XX|default)$/';
    private const SUCCESS_RANGE = '2XX';

    private readonly ResponseContentCheck $contentCheck;

    public function __construct()
    {
        $this->contentCheck = new ResponseContentCheck();
    }

    public function check(OperationScope $scope, SpecValidationContext $context): void
    {
        if ($scope->operation->responses === []) {
            $context->reporter->report('openapi.required', $scope->pointer . '/responses', 'The operation declares no responses.', 'Declare at least one response.');
        }
        $this->checkStatusSpecificModelString($scope, $context);
        $rawSuccessType = $context->target->isServer()
            ? $context->responseRules->serverRawSuccessContentType($scope->operation, $context->config->typedResponses)
            : null;
        foreach ($scope->operation->responses as $status => $response) {
            $responseScope = $this->responseScope($scope, (string) $status, $response, $context);
            $this->checkStatus($scope, (string) $status, $context);
            $this->contentCheck->check($responseScope, $rawSuccessType, $context);
            $context->checkFeatures($context->nodeAt($responseScope->pointer), $responseScope->pointer);
        }
    }

    private function checkStatusSpecificModelString(OperationScope $scope, SpecValidationContext $context): void
    {
        $config = $context->config;
        $lacksHandling = $context->target->isClient()
            ? !$config->generateFromArray
            : $context->target->isServer() && (!$config->typedResponses || !$config->generateToArray || $scope->method === 'head');
        if ($lacksHandling && $context->responseRules->supportsStatusSpecificModelStringSuccess($scope->operation, $context->spec->components)) {
            $context->reporter->report(
                'representation.response',
                $scope->pointer . '/responses',
                'Status-specific model and string responses require explicit representation handling.',
                'Enable model hydration for clients or typed responses and model serialization for non-HEAD servers.',
                true,
            );
        }
    }

    private function responseScope(OperationScope $scope, string $status, Response $response, SpecValidationContext $context): ResponseScope
    {
        $config = $context->config;
        $rules = $context->responseRules;
        $components = $context->spec->components;
        $pointer = RawNode::referencePointer(
            $scope->raw[OpenApi::RESPONSES][$status] ?? [],
            Diagnostic::append($scope->pointer . '/responses', $status),
        );
        $typedServer = $context->target->isServer() && $config->typedResponses && $config->generateToArray && $scope->method !== 'head';

        return new ResponseScope(
            $scope,
            $status,
            $response,
            $pointer,
            $typedServer && $rules->supportsServerSuccessAlternatives($scope->operation, $status, $components, $context->target->hasTypedFramework()),
            $typedServer && ResponseScope::isErrorStatus($status) && $rules->supportsServerJsonErrorAlternatives($response, $components),
        );
    }

    private function checkStatus(OperationScope $scope, string $status, SpecValidationContext $context): void
    {
        $statusPointer = Diagnostic::append($scope->pointer . '/responses', $status);
        if (preg_match(self::STATUS_PATTERN, $status) !== 1) {
            $context->reporter->report('response.status', $statusPointer, 'Invalid OpenAPI response status.', 'Use an exact HTTP status, a status range, or default.');
        }
        if ($status === self::SUCCESS_RANGE) {
            $context->reporter->report('feature.success-range', $statusPointer, 'Success status ranges are not mapped faithfully by the current generator.', 'Declare exact success statuses.');
        }
    }
}
